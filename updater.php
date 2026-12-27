<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

/** Public release metadata only. Store URLs, connection secrets and order data are never sent. */
final class Updater {
	const SLUG='seed-peddler-supplier-bridge';
	const REPO='seedpeddler/seed-peddler-supplier-bridge';
	const CACHE='spcb_public_release_v1';
	private static string $plugin='seed-peddler-supplier-bridge/seed-peddler-supplier-bridge.php';
	public static function boot(string $file): void {
		self::$plugin=plugin_basename($file);
		add_filter('pre_set_site_transient_update_plugins',array(self::class,'updates'));
		add_filter('plugins_api',array(self::class,'info'),20,3);
		add_action('delete_site_transient_update_plugins',static function(){delete_transient(self::CACHE);});
		add_action('load-update-core.php',static function(){if(current_user_can('update_plugins')&&!empty($_GET['force-check']))delete_transient(self::CACHE);});
		add_filter('plugin_row_meta',static function($links,$plugin){
			if($plugin===self::$plugin)$links[]='<a href="'.esc_url('https://github.com/'.self::REPO.'/releases').'">Official releases</a>';
			return $links;
		},10,2);
	}
	public static function release(): ?array {
		$cached=get_transient(self::CACHE);
		if(is_array($cached))return $cached?:null;
		$response=wp_safe_remote_get('https://api.github.com/repos/'.self::REPO.'/releases/latest',array('timeout'=>10,'redirection'=>0,'limit_response_size'=>256*1024,'headers'=>array('Accept'=>'application/vnd.github+json','User-Agent'=>'Seed-Peddler-Supplier-Bridge')));
		if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200){set_transient(self::CACHE,array(),15*MINUTE_IN_SECONDS);return null;}
		$data=json_decode(wp_remote_retrieve_body($response),true);
		$release=is_array($data)?self::validate($data):null;
		set_transient(self::CACHE,$release?:array(),$release?6*HOUR_IN_SECONDS:15*MINUTE_IN_SECONDS);
		return $release;
	}
	public static function validate(array $data): ?array {
		if(!empty($data['draft'])||!empty($data['prerelease'])||!preg_match('/^v?(\d+\.\d+\.\d+)$/D',(string)($data['tag_name']??''),$m))return null;
		$tag=$data['tag_name'];$package='https://github.com/'.self::REPO.'/releases/download/'.rawurlencode($tag).'/'.self::SLUG.'.zip';
		$found=false;foreach(($data['assets']??array()) as $asset)if(($asset['name']??'')===self::SLUG.'.zip'&&($asset['browser_download_url']??'')===$package&&($asset['state']??'uploaded')==='uploaded')$found=true;
		if(!$found)return null;
		return array('version'=>$m[1],'package'=>$package,'url'=>'https://github.com/'.self::REPO.'/releases/tag/'.rawurlencode($tag),'published'=>sanitize_text_field($data['published_at']??''),'notes'=>sanitize_textarea_field($data['body']??''));
	}
	public static function updates($transient) {
		if(!is_object($transient)||empty($transient->checked[self::$plugin]))return $transient;
		$release=self::release();if(!$release)return $transient;
		$item=(object)array('id'=>'https://github.com/'.self::REPO,'slug'=>self::SLUG,'plugin'=>self::$plugin,'new_version'=>$release['version'],'url'=>$release['url'],'package'=>$release['package'],'tested'=>'','requires'=>'6.6','requires_php'=>'8.2');
		if(version_compare($release['version'],$transient->checked[self::$plugin],'>')){
			$transient->response[self::$plugin]=$item;unset($transient->no_update[self::$plugin]);
		}else{
			unset($transient->response[self::$plugin]);$transient->no_update[self::$plugin]=$item;
		}
		return $transient;
	}
	public static function info($result,string $action,$args) {
		if($action!=='plugin_information'||($args->slug??'')!==self::SLUG)return $result;
		$r=self::release();if(!$r)return $result;
		return (object)array('name'=>'Seed Peddler Supplier Bridge','slug'=>self::SLUG,'version'=>$r['version'],'author'=>'Seed Peddler','homepage'=>'https://github.com/'.self::REPO,'requires'=>'6.6','requires_php'=>'8.2','download_link'=>$r['package'],'last_updated'=>$r['published'],'sections'=>array('description'=>'Supplier catalog, inventory and fulfillment synchronization for WooCommerce. Existing settings are retained when updating.','changelog'=>nl2br(esc_html($r['notes']))));
	}
}
