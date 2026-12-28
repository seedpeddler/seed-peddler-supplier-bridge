<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

/** Optional sidecar. Never writes core identities, products, orders or supplier settings. */
final class RetailLinking {
    const GROUP = 'spcb-retail-links';
    public static function boot(): void {
        add_action('admin_menu', static function(){ if(Multi::enabled()) add_submenu_page('woocommerce','Retail Catalog Linking','Retail Catalog Linking','manage_woocommerce','spcb-retail',array(RetailLinkAdmin::class,'page')); });
        add_action('admin_post_spcb_retail',array(RetailLinkAdmin::class,'save'));
        add_action('spcb_supplier_configuration_after',array(RetailLinkAdmin::class,'supplier_setting'));
        add_action('woocommerce_after_product_object_save',array(self::class,'product_saved'),50);
        add_action('deleted_post',array(self::class,'post_changed'),50);
        add_action('trashed_post',array(self::class,'post_changed'),50);
        add_action('save_post_product',array(self::class,'post_changed'),50);
        add_action('save_post_product_variation',array(self::class,'post_changed'),50);
        add_action('spcb_retail_audit',array(self::class,'audit_page'),10,4);
        add_action('spcb_retail_refresh',array(self::class,'refresh'),10,3);
    }
    public static function enabled(string $sid): bool {
        return Multi::enabled() && !empty(Multi::records()[$sid]['active']) && !empty(((array)get_option('spcb_retail_enabled',array()))[$sid]);
    }
    public static function set_enabled(string $sid,bool $enabled): void {
        Multi::connection($sid);
        Bridge::locked('retail-settings',static function()use($sid,$enabled){ $s=(array)get_option('spcb_retail_enabled',array());$s[$sid]=$enabled;update_option('spcb_retail_enabled',$s,false); });
    }
    public static function key(string $sid,int $source): string { return 'spcb_rl_map_'.$sid.'_'.$source; }
    public static function maps(string $sid): array {
        global $wpdb;
        $prefix='spcb_rl_map_'.$sid.'_';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like($prefix).'%'));
        return array_values(array_filter(array_map(static fn($r)=>maybe_unserialize($r->option_value),$rows), 'is_array'));
    }
    public static function url(string $url,string $base): bool {
        $u=wp_parse_url($url);$b=wp_parse_url($base);
        if(!$u||!$b||($u['scheme']??'')!=='https'||strtolower($u['host']??'')!==strtolower($b['host']??'')||isset($u['user'])||isset($u['pass'])||isset($u['fragment'])||($u['port']??443)!==443)return false;
        $path=rtrim($b['path']??'','/');
        return $path===''||($u['path']??'')===$path||str_starts_with($u['path']??'',$path.'/');
    }
    public static function queue(string $hook,array $args,int $delay=1): void {
        if(function_exists('as_schedule_single_action'))as_schedule_single_action(time()+$delay,$hook,$args,self::GROUP,true);
        elseif(!wp_next_scheduled($hook,$args))wp_schedule_single_event(time()+$delay,$hook,$args);
    }
    /** Separate endpoint, existing signing/verifier architecture; no new core operations. */
    public static function request(string $sid,string $op,array $payload): array {
        if(!self::enabled($sid))throw new \RuntimeException('Retail linking is disabled for this supplier.');
        $c=Multi::connection($sid);$peer=$c->settings()['peer'];
        if(!self::url($peer,$peer)||strlen($c->secret())<32)throw new \RuntimeException('Invalid configured supplier.');
        $body=wp_json_encode(array('op'=>$op,'payload'=>$payload));$t=(string)time();$nonce=bin2hex(random_bytes(16));
        $r=wp_safe_remote_post(rtrim($peer,'/').'/?rest_route=/modax-retail/v1/message',array('timeout'=>20,'redirection'=>0,'limit_response_size'=>2*MB_IN_BYTES,'headers'=>array('Content-Type'=>'application/json','Cache-Control'=>'no-store','X-SPCB-Time'=>$t,'X-SPCB-Nonce'=>$nonce,'X-SPCB-Signature'=>signature($body,$t,$nonce,$c->secret())),'body'=>$body));
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200)throw new \RuntimeException('Companion communication failed (HTTP '.(is_wp_error($r)?0:wp_remote_retrieve_response_code($r)).').');
        $data=json_decode(wp_remote_retrieve_body($r),true);if(!is_array($data)||($data['ok']??false)!==true)throw new \RuntimeException('Invalid companion response.');return $data;
    }
    public static function products(): array {
        global $wpdb;
        $ids=$wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_status <> 'auto-draft' ORDER BY ID");
        if(count($ids)>20000)throw new \RuntimeException('Catalog exceeds the 20,000 record audit limit; use a staged batch migration.');
        return array_values(array_filter(array_map('wc_get_product',$ids)));
    }
    private static function normalized(string $s): string { return strtolower(trim(preg_replace('/[^a-z0-9]+/i',' ',remove_accents(html_entity_decode($s,ENT_QUOTES,'UTF-8'))))); }
    public static function attrs($p): array {
        $out=array();foreach($p->get_attributes() as $k=>$a){$out[self::normalized((string)$k)]=is_object($a)?array_map(array(self::class,'normalized'),$a->get_options()):self::normalized((string)$a);}ksort($out);return $out;
    }
    /** Read-only, ordered candidates. An existing conflict never falls through to a weaker match. */
    public static function match(string $sid,array $row,array $products): array {
        $peer=Multi::connection($sid)->settings()['peer'];$id=(int)$row['id'];$map=get_option(self::key($sid,$id),array());
        if(isset($row['public'])&&!$row['public'])return array('source'=>$row,'method'=>'source_status','candidates'=>array(),'destination_id'=>$map['destination_id']??0,'status'=>'unpublished');
        $tests=array(
            'bridge'=>static fn($p)=>$p->get_meta('_spcb_peer')===$peer&&(int)$p->get_meta('_spcb_remote_id')===$id,
            'source_id'=>static fn($p)=>($p->get_meta('_spcb_peer')===$peer&&(int)$p->get_meta('_spcb_remote_variation')===$id)||((int)$p->get_meta('_sp_eg_source_id')===$id&&self::url((string)$p->get_meta('_sp_eg_source_url'),$peer)),
            'identifier'=>static fn($p)=>!empty($row['identifier'])&&$p->get_global_unique_id('edit')===$row['identifier'],
            'sku'=>static fn($p)=>!empty($row['sku'])&&in_array($row['sku'],array($p->get_sku('edit'),$p->get_meta('_spcb_source_sku'),$p->get_meta('_sp_eg_source_sku')),true),
            'name_attributes'=>static fn($p)=>self::normalized($p->get_name('edit'))===self::normalized($row['name'])&&self::attrs($p)===($row['attributes']??array()),
        );
        foreach($tests as $method=>$test){
            $c=array_values(array_filter($products,static function($p)use($test,$sid,$peer){$owner=Multi::product_supplier($p);return (!$owner||$owner===$sid)&&(!$p->get_meta('_spcb_peer')||$p->get_meta('_spcb_peer')===$peer)&&$test($p);}));
            if(!$c)continue;
            $ids=array_map(static fn($p)=>$p->get_id(),$c);$status=count($ids)>1?'ambiguous':($method==='name_attributes'?'review':'matched');
            if(count($ids)===1){$p=$c[0];if($p->get_status()!=='publish')$status='unpublished';elseif(!self::url($p->get_permalink(),home_url()))$status='invalid_url';elseif($map&&($map['destination_id']??0)!==$p->get_id())$status='conflict';elseif($map&&($map['approved']??false))$status='linked';}
            return array('source'=>$row,'method'=>$method,'candidates'=>$ids,'destination_id'=>count($ids)===1?$ids[0]:0,'status'=>$status);
        }
        if($map)return array('source'=>$row,'method'=>'approved','candidates'=>array((int)$map['destination_id']),'destination_id'=>(int)$map['destination_id'],'status'=>wc_get_product($map['destination_id'])?'linked':'missing_destination');
        return array('source'=>$row,'method'=>'none','candidates'=>array(),'destination_id'=>0,'status'=>'unmatched');
    }
    public static function start_audit(string $sid): void {
        if(!self::enabled($sid))throw new \RuntimeException('Enable this supplier module first.');
        $run=wp_generate_uuid4();update_option('spcb_rl_audit_'.$sid,array('run'=>$run,'started'=>time(),'complete'=>false,'rows'=>array(),'errors'=>array()),false);
        self::queue('spcb_retail_audit',array($sid,1,$run,0));
    }
    public static function audit_page(string $sid,int $page,string $run,int $attempt=0): void {
        if(!self::enabled($sid))return;
        $audit=get_option('spcb_rl_audit_'.$sid,array());if(($audit['run']??'')!==$run)return;
        try {
            $d=self::request($sid,'catalog',array('page'=>$page));
            if(!isset($d['items'],$d['pages'])||!is_array($d['items'])||$d['pages']>1000)throw new \RuntimeException('Invalid catalog page.');
            $products=self::products();foreach($d['items'] as $row){if(empty($row['id'])||!self::url($row['source_url']??'',Multi::connection($sid)->settings()['peer']))throw new \RuntimeException('Invalid source identity or permalink.');$audit['rows'][(int)$row['id']]=self::match($sid,$row,$products);}
            if($page<(int)$d['pages'])self::queue('spcb_retail_audit',array($sid,$page+1,$run,0));
            else {
                $used=array();foreach($audit['rows'] as $source=>$r)if($r['destination_id'])$used[$r['destination_id']][]=$source;
                foreach($used as $sources)if(count($sources)>1)foreach($sources as $source)$audit['rows'][$source]['status']='conflict';
                foreach(self::maps($sid) as $m)if(!isset($audit['rows'][$m['source_id']]))$audit['rows'][$m['source_id']]=array('source'=>array('id'=>$m['source_id'],'name'=>$m['source_name'],'source_url'=>$m['source_url']),'method'=>'approved','candidates'=>array($m['destination_id']),'destination_id'=>$m['destination_id'],'status'=>'discontinued');
                $audit['complete']=true;$audit['finished']=time();
            }
            $audit['error']='';update_option('spcb_rl_audit_'.$sid,$audit,false);
        }catch(\Throwable $e){$audit['error']=$e->getMessage();$audit['errors'][]=array('page'=>$page,'time'=>time(),'message'=>$e->getMessage());$audit['errors']=array_slice($audit['errors'],-20);update_option('spcb_rl_audit_'.$sid,$audit,false);if($attempt<3)self::queue('spcb_retail_audit',array($sid,$page,$run,$attempt+1),30*2**$attempt);}
    }
    public static function approve(string $sid,int $source,int $destination,bool $manual=false): array {
        if(!self::enabled($sid))throw new \RuntimeException('Module disabled.');
        return Bridge::locked('retail-map-write',static function()use($sid,$source,$destination,$manual){
            $a=get_option('spcb_rl_audit_'.$sid,array());$r=$a['rows'][$source]??null;
            if(empty($a['complete'])||!$r||time()-(int)$a['finished']>DAY_IN_SECONDS||in_array($r['status'],array('discontinued'),true)||empty($r['source']['public']))throw new \RuntimeException('Run a complete fresh audit of a public source before approval.');
            $fresh=self::match($sid,$r['source'],self::products());
            if(!$manual&&(!in_array($r['status'],array('matched','linked'),true)||!in_array($fresh['status'],array('matched','linked'),true)||$fresh['destination_id']!==$destination))throw new \RuntimeException('Candidate changed or requires individual manual confirmation.');
            $p=wc_get_product($destination);if(!$p||$p->get_status()!=='publish'||!self::url($p->get_permalink(),home_url()))throw new \RuntimeException('Choose an existing published destination on this retailer.');
            $owner=Multi::product_supplier($p);if(($owner&&$owner!==$sid)||($p->get_meta('_spcb_peer')&&$p->get_meta('_spcb_peer')!==Multi::connection($sid)->settings()['peer'])||((int)$p->get_meta('_spcb_remote_id')&&(int)$p->get_meta('_spcb_remote_id')!==$source))throw new \RuntimeException('Destination has a different core supplier/source identity; it cannot be reassigned here.');
            foreach(Multi::records() as $ownerId=>$unused)foreach(self::maps($ownerId) as $m)if(($ownerId!==$sid||$m['source_id']!==$source)&&$m['destination_id']===$destination)throw new \RuntimeException('Destination is already assigned to another supplier/source.');
            $old=get_option(self::key($sid,$source),array());
            $map=array('supplier'=>$sid,'source_website'=>Multi::connection($sid)->settings()['peer'],'source_id'=>$source,'source_name'=>$r['source']['name'],'source_url'=>$r['source']['source_url'],'source_parent'=>(int)($r['source']['parent_id']??0),'source_type'=>$r['source']['type']??'simple','destination_id'=>$destination,'destination_name'=>$p->get_name(),'destination_url'=>$p->get_permalink(),'destination_parent'=>$p->get_parent_id(),'destination_type'=>$p->get_type(),'approved'=>true,'approved_by'=>get_current_user_id(),'approved_at'=>time(),'method'=>$manual?'manual':$fresh['method'],'version'=>(int)($old['version']??0)+1,'status'=>'pending_sync','last_success'=>(int)($old['last_success']??0));
            update_option(self::key($sid,$source),$map,false);self::queue('spcb_retail_refresh',array($sid,$source,0));return $map;
        });
    }
    public static function product_saved($p): void {
        $sid=Multi::product_supplier($p);if(!$sid||!self::enabled($sid))return;
        $source=(int)$p->get_meta('_spcb_remote_id');$m=get_option(self::key($sid,$source),array());
        if(!empty($m['approved'])&&$m['destination_id']===$p->get_id())self::queue('spcb_retail_refresh',array($sid,$source,0),5);
    }
    public static function post_changed(int $id): void {
        if(!Multi::enabled())return;
        foreach(Multi::records() as $sid=>$s)if(self::enabled($sid))foreach(self::maps($sid) as $m)if($m['destination_id']===$id&&$m['approved'])self::queue('spcb_retail_refresh',array($sid,$m['source_id'],0),5);
    }
    public static function refresh(string $sid,int $source,int $attempt=0): void {
        if(!self::enabled($sid))return;
        try{Bridge::locked('retail-map-write',static function()use($sid,$source){
            $m=get_option(self::key($sid,$source),array());if(empty($m['approved']))return;
            $p=wc_get_product($m['destination_id']);$owner=$p?Multi::product_supplier($p):'';
            $valid=$p&&$p->get_status()==='publish'&&self::url($p->get_permalink(),home_url())&&(!$owner||$owner===$sid)&&(!$p->get_meta('_spcb_remote_id')||(int)$p->get_meta('_spcb_remote_id')===$source)&&(!$p->get_meta('_spcb_peer')||$p->get_meta('_spcb_peer')===$m['source_website']);
            $m['destination_url']=$valid?$p->get_permalink():'';$m['destination_name']=$p?$p->get_name():$m['destination_name'];$m['destination_parent']=$p?$p->get_parent_id():$m['destination_parent'];
            $payload=array('source_id'=>$source,'source_parent'=>$m['source_parent'],'destination_id'=>$m['destination_id'],'destination_url'=>$m['destination_url'],'destination_parent'=>$m['destination_parent'],'active'=>$valid);
            if(($m['pending']??null)!==$payload){$m['version']++;$m['pending']=$payload;}
            update_option(self::key($sid,$source),$m,false);
            $r=self::request($sid,'mapping',$payload+array('version'=>$m['version']));
            if(($r['source_id']??0)!==$source||($r['version']??0)!==$m['version'])throw new \RuntimeException('Mapping acknowledgment mismatch.');
            if(!empty($r['source_url'])&&self::url($r['source_url'],$m['source_website']))$m['source_url']=$r['source_url'];
            $m['status']=$valid?'linked':'unpublished';$m['last_success']=time();$m['error']='';unset($m['pending']);update_option(self::key($sid,$source),$m,false);
        });}catch(\Throwable $e){$m=get_option(self::key($sid,$source),array());if($m){$m['status']='failed';$m['error']=$e->getMessage();update_option(self::key($sid,$source),$m,false);}wc_get_logger()->warning('Supplier '.$sid.', source '.$source.': '.$e->getMessage(),array('source'=>'spcb-retail-links'));if($attempt<3)self::queue('spcb_retail_refresh',array($sid,$source,$attempt+1),30*2**$attempt);}
    }
    public static function stop(): void {
        foreach(array('spcb_retail_audit','spcb_retail_refresh') as $h){wp_unschedule_hook($h);if(function_exists('as_unschedule_all_actions'))as_unschedule_all_actions($h,null,self::GROUP);}
    }
}
