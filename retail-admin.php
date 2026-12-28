<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

final class RetailLinkAdmin {
    public static function form(string $sid,string $op,string $label): void {
        echo '<form method="post" style="display:inline-block;margin:4px" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('spcb_retail');echo '<input type="hidden" name="action" value="spcb_retail"><input type="hidden" name="supplier" value="'.esc_attr($sid).'"><button class="button" name="operation" value="'.esc_attr($op).'">'.esc_html($label).'</button></form>';
    }
    public static function supplier_setting(string $sid): void {
        if($sid==='new'||!isset(Multi::records()[$sid]))return;
        echo '<h2>Retail Catalog Linking</h2><p>Optional, isolated metadata linking. Does not change synchronization or fulfillment settings.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('spcb_retail');echo '<input type="hidden" name="action" value="spcb_retail"><input type="hidden" name="operation" value="enable"><input type="hidden" name="supplier" value="'.esc_attr($sid).'"><label><input type="checkbox" name="enabled" value="1" '.checked(RetailLinking::enabled($sid),true,false).'> Enable Retail Catalog Linking</label> ';submit_button('Save linking setting','secondary','submit',false);echo '</form><p><a href="'.esc_url(admin_url('admin.php?page=spcb-retail&supplier='.$sid)).'">Review product associations</a></p>';
    }
    public static function save(): void {
        if(!current_user_can('manage_woocommerce')||!Multi::enabled())wp_die('Not allowed.',403);check_admin_referer('spcb_retail');
        $sid=sanitize_key(wp_unslash($_POST['supplier']??''));$op=sanitize_key(wp_unslash($_POST['operation']??''));
        try{
            Multi::connection($sid);
            if($op==='enable')RetailLinking::set_enabled($sid,!empty($_POST['enabled']));
            else {
                if(!RetailLinking::enabled($sid))throw new \RuntimeException('Enable Retail Catalog Linking first.');
                if($op==='audit')RetailLinking::start_audit($sid);
                elseif($op==='approve')RetailLinking::approve($sid,absint($_POST['source']??0),absint($_POST['destination']??0),!empty($_POST['manual']));
                elseif($op==='bulk'){
                    $a=get_option('spcb_rl_audit_'.$sid,array());$n=0;
                    foreach(($a['rows']??array()) as $id=>$r)if($r['status']==='matched'&&$r['method']!=='name_attributes'){RetailLinking::approve($sid,(int)$id,(int)$r['destination_id']);$n++;}
                    set_transient('spcb_rl_notice_'.get_current_user_id(),$n.' verified associations approved.',60);
                }elseif($op==='refresh')foreach(RetailLinking::maps($sid) as $m)RetailLinking::queue('spcb_retail_refresh',array($sid,$m['source_id'],0));
                elseif($op==='export'){self::csv($sid);exit;}
                elseif($op==='report'){self::report_csv($sid);exit;}
                elseif($op==='import'){
                    // Two-stage CSV: parsing only prepares proposals; a later explicit approval commits each.
                    $file=$_FILES['mapping_csv']??array();if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||($file['size']??0)>1024*1024||!is_uploaded_file($file['tmp_name']??''))throw new \RuntimeException('Choose a CSV smaller than 1 MB.');
                    $h=fopen($file['tmp_name'],'r');$header=fgetcsv($h,0,',','"','');if($header!==array('supplier','source_id','destination_id'))throw new \RuntimeException('CSV header must be supplier,source_id,destination_id.');
                    $rows=array();while(($r=fgetcsv($h,0,',','"',''))!==false){if(count($rows)>=10000||count($r)!==3||$r[0]!==$sid||!ctype_digit($r[1])||!ctype_digit($r[2])||!(int)$r[1]||!(int)$r[2])throw new \RuntimeException('Invalid or cross-supplier CSV row.');$rows[]=array('source'=>(int)$r[1],'destination'=>(int)$r[2]);}fclose($h);
                    update_option('spcb_rl_import_'.get_current_user_id(),array('supplier'=>$sid,'rows'=>$rows,'time'=>time()),false);
                }elseif($op==='commit_import'){
                    $preview=get_option('spcb_rl_import_'.get_current_user_id(),array());if(($preview['supplier']??'')!==$sid||time()-($preview['time']??0)>3600)throw new \RuntimeException('Import preview expired.');
                    foreach($preview['rows'] as $r)RetailLinking::approve($sid,$r['source'],$r['destination'],true);delete_option('spcb_rl_import_'.get_current_user_id());
                }else throw new \RuntimeException('Unknown operation.');
            }
        }catch(\Throwable $e){set_transient('spcb_rl_notice_'.get_current_user_id(),'Stopped: '.$e->getMessage(),60);}
        wp_safe_redirect(admin_url('admin.php?page=spcb-retail&supplier='.$sid));exit;
    }
    private static function csv(string $sid): void {
        nocache_headers();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="retail-links.csv"');$h=fopen('php://output','w');
        fputcsv($h,array('supplier','source_id','destination_id'),',','"','');foreach(RetailLinking::maps($sid) as $m)fputcsv($h,array($sid,$m['source_id'],$m['destination_id']),',','"','');fclose($h);
    }
    private static function report_csv(string $sid): void {
        nocache_headers();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="retail-reconciliation-report.csv"');$h=fopen('php://output','w');
        fputcsv($h,array('supplier','source_id','source_name','source_url','destination_id','destination_url','audit_status','match_method','sync_status','last_success','error'),',','"','');
        $maps=array_column(RetailLinking::maps($sid),null,'source_id');$audit=get_option('spcb_rl_audit_'.$sid,array());
        foreach(($audit['rows']??array()) as $id=>$r){$m=$maps[$id]??array();$p=wc_get_product($r['destination_id']);$cells=array($sid,$id,$r['source']['name'],$r['source']['source_url'],$r['destination_id'],$p?$p->get_permalink():'',$r['status'],$r['method'],$m['status']??'',empty($m['last_success'])?'':gmdate('c',$m['last_success']),$m['error']??'');$cells=array_map(static fn($v)=>preg_match('/^[=+@\-\t\r\n]/',(string)$v)?"'".$v:$v,$cells);fputcsv($h,$cells,',','"','');}fclose($h);
    }
    public static function page(): void {
        if(!current_user_can('manage_woocommerce')||!Multi::enabled())return;
        $sid=sanitize_key($_GET['supplier']??'');echo '<div class="wrap"><h1>Retail Catalog Linking</h1><p>Audits do not create, edit or delete products. Approval writes separate link metadata only. Core supplier identities and fulfillment are never reassigned here.</p><form method="get"><input type="hidden" name="page" value="spcb-retail"><label>Supplier <select name="supplier"><option value="">Choose supplier</option>';
        foreach(Multi::records() as $id=>$s)echo '<option value="'.esc_attr($id).'" '.selected($id,$sid,false).'>'.esc_html($s['name']).'</option>';echo '</select></label> <button class="button">Select supplier</button></form>';
        if(!isset(Multi::records()[$sid])){echo '</div>';return;}
        self::supplier_setting($sid);$notice=get_transient('spcb_rl_notice_'.get_current_user_id());delete_transient('spcb_rl_notice_'.get_current_user_id());if($notice)echo '<div class="notice notice-info"><p>'.esc_html($notice).'</p></div>';
        if(!RetailLinking::enabled($sid)){echo '<p>Disabled. No linking requests or jobs run for this supplier.</p></div>';return;}
        foreach(array('audit'=>'Run read-only reconciliation audit','bulk'=>'Approve verified matches','refresh'=>'Refresh permalinks / synchronize approved links','export'=>'Export approved mappings CSV','report'=>'Export reconciliation report CSV') as $op=>$label)self::form($sid,$op,$label);
        $a=get_option('spcb_rl_audit_'.$sid,array());$maps=array_column(RetailLinking::maps($sid),null,'source_id');
        echo '<p>Audit: '.esc_html(!$a?'Not run':(!empty($a['complete'])?'Complete '.wp_date('Y-m-d H:i',$a['finished']):'Pending / running')).'</p>';
        if(!empty($a['error']))echo '<div class="notice notice-error"><p>'.esc_html($a['error']).'</p></div>';
        $counts=array();foreach(($a['rows']??array()) as $r){$counts[$r['status']]=($counts[$r['status']]??0)+1;}echo '<p>';foreach($counts as $state=>$n)echo esc_html($state.': '.$n.' · ');echo '</p>';
        $search=sanitize_text_field(wp_unslash($_GET['s']??''));$status=sanitize_key($_GET['status']??'');
        echo '<form method="get"><input type="hidden" name="page" value="spcb-retail"><input type="hidden" name="supplier" value="'.esc_attr($sid).'"><input aria-label="Search associations" name="s" value="'.esc_attr($search).'"><select aria-label="Mapping status" name="status"><option value="">All statuses</option>';foreach(array_keys($counts) as $state)echo '<option '.selected($state,$status,false).'>'.esc_html($state).'</option>';echo '</select> <button class="button">Filter</button></form>';
        $rows=array_filter($a['rows']??array(),static fn($r)=>(!$status||$status===$r['status'])&&(!$search||stripos(wp_json_encode($r),$search)!==false));$page=max(1,absint($_GET['paged']??1));
        echo '<table class="widefat striped"><thead><tr>';foreach(array('Supplier','Source product','Source ID','Destination product','Destination ID','Mapping status','Last synchronized','Actions') as $h)echo '<th>'.esc_html($h).'</th>';echo '</tr></thead><tbody>';
        foreach(array_slice($rows,($page-1)*50,50,true) as $id=>$r){$m=$maps[$id]??array();$p=wc_get_product($r['destination_id']);echo '<tr><td>'.esc_html(Multi::records()[$sid]['name']).'</td><td>'.esc_html($r['source']['name']).'</td><td>'.absint($id).'</td><td>'.esc_html($p?$p->get_name():'Missing / choose below').'</td><td>'.absint($r['destination_id']).'</td><td>'.esc_html($r['status'].' / '.$r['method'].' / '.($m['status']??'not approved')).'</td><td>'.esc_html(empty($m['last_success'])?'Never':wp_date('Y-m-d H:i',$m['last_success'])).'<br>'.esc_html($m['error']??'').'</td><td>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('spcb_retail');echo '<input type="hidden" name="action" value="spcb_retail"><input type="hidden" name="operation" value="approve"><input type="hidden" name="supplier" value="'.esc_attr($sid).'"><input type="hidden" name="source" value="'.absint($id).'"><label>Destination ID <input name="destination" type="number" min="1" value="'.absint($r['destination_id']).'"></label><br><label><input type="checkbox" name="manual" value="1"> Confirm manual association / correction</label><br><button class="button">Approve association</button></form></td></tr>';
        }echo '</tbody></table><p>'.count($rows).' matching records. Page '.$page.' of '.max(1,(int)ceil(count($rows)/50)).'. ';for($i=1;$i<=ceil(count($rows)/50);$i++)echo '<a href="'.esc_url(add_query_arg(array('paged'=>$i))).'">'.$i.'</a> ';echo '</p>';
        echo '<details><summary>Audit synchronization errors</summary><pre>'.esc_html(wp_json_encode($a['errors']??array(),JSON_PRETTY_PRINT)).'</pre></details><h2>Import approved mappings</h2><p>CSV columns: supplier,source_id,destination_id. Import previews only; confirmation revalidates every destination against the latest audit. Earlier rows may already be approved if a later row fails; reimport is safe.</p><form enctype="multipart/form-data" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('spcb_retail');echo '<input type="hidden" name="action" value="spcb_retail"><input type="hidden" name="supplier" value="'.esc_attr($sid).'"><input type="hidden" name="operation" value="import"><input type="file" name="mapping_csv" accept=".csv" required><button class="button">Preview import</button></form>';
        $preview=get_option('spcb_rl_import_'.get_current_user_id(),array());if(($preview['supplier']??'')===$sid){echo '<pre>'.esc_html(wp_json_encode($preview['rows'],JSON_PRETTY_PRINT)).'</pre>';self::form($sid,'commit_import','Confirm imported associations');}echo '</div>';
    }
}
