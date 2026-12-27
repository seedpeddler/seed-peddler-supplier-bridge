<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

/** Retailer-only editorial dates take precedence over source publication dates. */
final class CatalogDates {
	public static function boot(): void {
		add_action('admin_menu', static function() {
			if (Multi::enabled()) add_submenu_page('woocommerce', 'Collection publish dates', 'Collection publish dates', 'manage_woocommerce', 'spcb-dates', array(self::class, 'page'));
		});
		add_action('admin_post_spcb_dates', array(self::class, 'save'));
	}
	public static function timestamp(string $date, string $time = '00:00:00'): int {
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date.' '.$time, wp_timezone());
		if (!$d || $d->format('Y-m-d H:i:s') !== $date.' '.$time || $d->getTimestamp() > time()) throw new \RuntimeException('Use valid dates no later than today in the store timezone.');
		return $d->getTimestamp();
	}
	public static function target($product, ?array $rules = null): int {
		$rules ??= (array)get_option('spcb_editorial_dates', array());
		$categories = $product->get_category_ids();
		foreach ($rules as $rule) {
			if (!empty($rule['default'])) return self::timestamp((string)$rule['date'], (string)($rule['time'] ?? '00:00:00'));
			$term = get_term((int)($rule['category'] ?? 0), 'product_cat');
			if (!$term || is_wp_error($term)) continue;
			$children = get_term_children($term->term_id, 'product_cat');
			$ids = array_merge(array($term->term_id), is_wp_error($children) ? array() : array_map('intval', $children));
			if (array_intersect($categories, $ids)) return self::timestamp((string)$rule['date'], (string)($rule['time'] ?? '00:00:00'));
		}
		return 0;
	}
	public static function apply_to($product): void {
		if (!Multi::enabled()) return;
		$timestamp = self::target($product);
		if ($timestamp) $product->set_date_created($timestamp);
	}
	public static function save(): void {
		if (!current_user_can('manage_woocommerce') || !Multi::enabled()) wp_die('Not allowed.');
		check_admin_referer('spcb_dates');
		try {
			Bridge::locked('editorial-dates', static function() {
				$rules = array(); $previous=(array)get_option('spcb_editorial_dates', array());
				for ($i=0; $i<3; ++$i) {
					$id = absint($_POST['category'][$i] ?? 0); $date = sanitize_text_field(wp_unslash($_POST['date'][$i] ?? ''));
					$term = get_term($id, 'product_cat');
					if (!$term || is_wp_error($term)) throw new \RuntimeException('Select three existing categories.');
					$old=$previous[$i]??array();
					$time=($old['category']??0)===$id && ($old['date']??'')===$date ? ($old['time']??'00:00:00') : current_datetime()->format('H:i:s');
					self::timestamp($date, $time); $rules[] = array('category'=>$id, 'date'=>$date, 'time'=>$time);
				}
				if (count(array_unique(array_column($rules, 'category'))) !== 3) throw new \RuntimeException('Select distinct categories.');
				$args=array('post_type'=>'product', 'post_status'=>array('publish','draft','pending','private','future'), 'numberposts'=>-1, 'fields'=>'ids');
				$fallback=sanitize_text_field(wp_unslash($_POST['other_date']??''));
				if ($fallback!=='') {
					self::timestamp($fallback);
					if ($fallback >= min(array_column($rules,'date'))) throw new \RuntimeException('Other products must precede all featured collection dates.');
					$rules[]=array('default'=>true,'category'=>0,'date'=>$fallback,'time'=>'00:00:00');
				} else $args['tax_query']=array(array('taxonomy'=>'product_cat','field'=>'term_id','terms'=>array_column($rules,'category'),'include_children'=>true));
				$ids = get_posts($args);
				$backup = array('time'=>time(), 'rules'=>get_option('spcb_editorial_dates', array()), 'products'=>array());
				foreach ($ids as $id) { $p=wc_get_product($id); if ($p) $backup['products'][$id]=array('date'=>$p->get_date_created() ? $p->get_date_created()->getTimestamp() : null, 'status'=>$p->get_status()); }
				// Save rollback values before making any product changes.
				$original=get_option('spcb_editorial_dates_backup', false);
				if ($original===false) add_option('spcb_editorial_dates_backup', $backup, '', false);
				else { $original['products'] += $backup['products']; update_option('spcb_editorial_dates_backup', $original, false); }
				update_option('spcb_editorial_dates_last_backup', $backup, false);
				update_option('spcb_editorial_dates', $rules, false);
				$count=0;
				foreach ($ids as $id) {
					$c = wc_get_product($id); $sid = Multi::product_supplier($c);
					$apply = static function() use ($id, &$count) { $p=wc_get_product($id); if (!$p) return; self::apply_to($p); $p->save(); ++$count; };
					if ($sid) Multi::connection($sid)->locked('import-'.absint($c->get_meta('_spcb_remote_id')), $apply); else $apply();
				}
				set_transient('spcb_dates_notice_'.get_current_user_id(), $count.' products updated. Publication status, imagery and stock were preserved.', 60);
			});
		} catch (\Throwable $e) { set_transient('spcb_dates_notice_'.get_current_user_id(), 'Update stopped: '.$e->getMessage(), 60); }
		wp_safe_redirect(admin_url('admin.php?page=spcb-dates')); exit;
	}
	public static function page(): void {
		if (!current_user_can('manage_woocommerce') || !Multi::enabled()) return;
		$notice=get_transient('spcb_dates_notice_'.get_current_user_id()); delete_transient('spcb_dates_notice_'.get_current_user_id());
		$rules=(array)get_option('spcb_editorial_dates', array());
		$today=new \DateTimeImmutable('today', wp_timezone());
		$names=array('Donkey Butter','Cherry Bang Bang','Bakers Dozen Reloaded');
		$terms=get_terms(array('taxonomy'=>'product_cat','hide_empty'=>false));
		echo '<div class="wrap"><h1>Collection publish dates</h1>';
		if ($notice) echo '<div class="notice notice-info"><p>'.esc_html($notice).'</p></div>';
		echo '<p>Retailer only. Dates use '.esc_html(wp_timezone_string()).'. Today is '.esc_html($today->format('Y-m-d')).'. Products and child categories are included; the first matching row wins. Supplier sync preserves these fixed dates. Existing publication status and images remain unchanged.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
		wp_nonce_field('spcb_dates'); echo '<input type="hidden" name="action" value="spcb_dates"><table class="form-table">';
		for ($i=0;$i<3;++$i) {
			$default=get_term_by('name',$names[$i],'product_cat'); $selected=(int)($rules[$i]['category']??($default?$default->term_id:0));
			echo '<tr><th>Priority '.($i+1).'</th><td><select name="category['.$i.']" aria-label="Category '.($i+1).'">';
			if (!is_wp_error($terms)) foreach ($terms as $t) echo '<option value="'.absint($t->term_id).'" '.selected($selected,$t->term_id,false).'>'.esc_html($t->name).'</option>';
			echo '</select> <input type="date" name="date['.$i.']" aria-label="Date '.($i+1).'" required value="'.esc_attr($rules[$i]['date']??$today->modify('-'.$i.' days')->format('Y-m-d')).'"></td></tr>';
		}
		$other=''; foreach ($rules as $rule) if (!empty($rule['default'])) $other=$rule['date'];
		echo '<tr><th><label for="spcb-other-date">All other products</label></th><td><input id="spcb-other-date" type="date" name="other_date" value="'.esc_attr($other).'"><p>Optional fixed publication date for every product outside the three collections. Must be earlier than all three dates. Includes future imported products; publication status is preserved.</p></td></tr></table>'; submit_button('Apply collection dates'); echo '</form></div>';
	}
}
