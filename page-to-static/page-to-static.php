<?php
/**
 * Plugin Name:  Page to Static | تبدیل سایت به استاتیک
 * Description:  کل سایت وردپرس (یا چند صفحه‌ی انتخابی) را به HTML/CSS/JS استاتیک تبدیل می‌کند و برای فرم‌ها و جستجو، بک‌اند سبک PHP می‌سازد.
 * Version:      2.7.0
 * Requires PHP: 7.4
 * License:      GPL-2.0-or-later
 * Text Domain:  page-to-static
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PTS_DIR', plugin_dir_path( __FILE__ ) );
define( 'PTS_URL', plugin_dir_url( __FILE__ ) );
define( 'PTS_VER', '2.7.0' );

final class PTS_Plugin {

	const UA     = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
	const BUDGET = 12; // seconds of work per AJAX step.

	private static $instance = null;

	// Job state (persisted in state.json between AJAX steps).
	private $job     = '';
	private $job_dir = '';
	private $out     = '';
	private $st      = [];
	private $opt     = [];
	private $map     = []; // absolute url => relative path in export
	private $used    = []; // relative path => absolute url
	private $log     = [];

	// Per-page context.
	private $page_url = '';
	private $cur_dir  = '';
	private $cur_out  = '';
	private $home     = '';
	private $flags    = [ 'forms' => false, 'search' => false ];
	private $admin_pass = '';
	private $ui_saved   = [];

	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'wp_ajax_pts_start', [ $this, 'ajax_start' ] );
		add_action( 'wp_ajax_pts_step', [ $this, 'ajax_step' ] );
		add_action( 'wp_ajax_pts_finish', [ $this, 'ajax_finish' ] );
		add_action( 'wp_ajax_pts_diag', [ $this, 'ajax_diag' ] );
		add_action( 'admin_post_pts_download', [ $this, 'download_zip' ] );
		add_filter( 'page_row_actions', [ $this, 'row_action' ], 10, 2 );
		add_filter( 'show_admin_bar', [ $this, 'hide_admin_bar' ] );
	}

	/* ================================================================== *
	 * Admin UI
	 * ================================================================== */

	public function hide_admin_bar( $show ) {
		return isset( $_GET['pts_export'] ) ? false : $show; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function menu() {
		add_management_page( 'تبدیل سایت به استاتیک', 'سایت ← استاتیک', 'manage_options', 'page-to-static', [ $this, 'render' ] );
	}

	public function enqueue( $hook ) {
		if ( 'tools_page_page-to-static' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'pts-admin', PTS_URL . 'admin/admin.css', [], PTS_VER );
		wp_enqueue_script( 'pts-admin', PTS_URL . 'admin/admin.js', [], PTS_VER, true );
		wp_localize_script( 'pts-admin', 'PTS', [
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'pts_ajax' ),
		] );
	}

	public function row_action( $actions, $post ) {
		if ( current_user_can( 'manage_options' ) ) {
			$url            = admin_url( 'tools.php?page=page-to-static&page_id=' . (int) $post->ID );
			$actions['pts'] = '<a href="' . esc_url( $url ) . '">خروجی استاتیک</a>';
		}
		return $actions;
	}

	private function opt_row( $name, $checked, $title, $desc ) {
		if ( array_key_exists( $name, $this->ui_saved ) ) {
			$checked = (bool) $this->ui_saved[ $name ];
		}
		printf(
			'<label class="pts-opt"><input type="checkbox" name="%1$s" value="1"%2$s><span><strong>%3$s</strong><small>%4$s</small></span></label>',
			esc_attr( $name ),
			checked( $checked, true, false ),
			esc_html( $title ),
			esc_html( $desc )
		);
	}

	/** A labelled text/number input shown only when its feature switch is on. */
	private function field_row( $needs, $id, $name, $type, $label, $help, $value, $extra = '' ) {
		printf(
			'<label class="pts-field" for="%1$s"%2$s><strong>%3$s</strong><input type="%4$s" id="%1$s" name="%5$s" value="%6$s" dir="ltr"%7$s><small>%8$s</small></label>',
			esc_attr( $id ),
			$needs ? ' data-needs="' . esc_attr( $needs ) . '"' : '',
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $name ),
			esc_attr( $value ),
			$extra ? ' ' . $extra : '',
			esc_html( $help )
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$sel    = isset( $_GET['page_id'] ) ? absint( $_GET['page_id'] ) : 0; // phpcs:ignore
		$types  = array_diff_key( get_post_types( [ 'public' => true ], 'objects' ), [ 'attachment' => 1 ] );
		$pages  = get_pages( [ 'post_status' => [ 'publish', 'draft', 'private' ] ] );
		$saved          = get_user_meta( get_current_user_id(), 'pts_last_opts', true );
		$this->ui_saved = is_array( $saved ) ? $saved : [];
		$pt_chk         = $sel ? [] : ( isset( $this->ui_saved['types'] ) && is_array( $this->ui_saved['types'] ) ? $this->ui_saved['types'] : [ 'page' ] );
		$val            = function ( $k, $d = '' ) {
			return isset( $this->ui_saved[ $k ] ) && is_scalar( $this->ui_saved[ $k ] ) ? (string) $this->ui_saved[ $k ] : $d;
		};
		$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$woo    = function_exists( 'wc_get_page_id' );
		$counts = [];
		foreach ( $types as $slug => $obj ) {
			$c               = wp_count_posts( $slug );
			$counts[ $slug ] = isset( $c->publish ) ? (int) $c->publish : 0;
		}
		?>
		<div class="wrap pts-wrap" dir="rtl">

			<div class="pts-hero">
				<div>
					<h1>ساخت نسخه‌ی سبک و سریع از سایت <span class="pts-ver">v<?php echo esc_html( PTS_VER ); ?></span></h1>
					<p>این ابزار از سایت <bdi><?php echo esc_html( $host ); ?></bdi> یک «کپی ثابت» می‌سازد که روی هر هاستی بدون وردپرس کار می‌کند. نتیجه یک فایل ZIP است که همه‌ی صفحه‌ها داخلش قرار دارد.</p>
				</div>
				<div class="pts-stats">
					<?php
					$shown = 0;
					foreach ( $types as $slug => $obj ) {
						if ( $counts[ $slug ] < 1 || $shown >= 3 ) {
							continue;
						}
						$shown++;
						printf( '<div class="pts-stat"><b>%d</b><span>%s</span></div>', (int) $counts[ $slug ], esc_html( $obj->labels->name ) );
					}
					?>
				</div>
			</div>

			<div class="pts-howto">
				<div><i>۱</i><b>انتخاب کنید</b><span>چه چیزی کپی شود. معمولاً حالت پیش‌فرض خوب است.</span></div>
				<div><i>۲</i><b>دکمه‌ی سبز را بزنید</b><span>افزونه از سایت شما کپی می‌گیرد. چند دقیقه صبر کنید.</span></div>
				<div><i>۳</i><b>فایل ZIP را آپلود کنید</b><span>فایل دانلودشده را باز کنید و محتوایش را روی هاست بریزید.</span></div>
			</div>

			<details class="pts-glossary">
				<summary>معنی چند کلمه‌ای که شاید ندانید</summary>
				<dl>
					<dt>نسخه‌ی ثابت (استاتیک)</dt><dd>کپیِ آماده‌ی صفحه‌های سایت. دیگر برای نمایش هر صفحه به وردپرس و پایگاه‌داده نیاز نیست، پس سریع‌تر و امن‌تر است.</dd>
					<dt>ZIP</dt><dd>یک فایل فشرده که همه‌ی فایل‌های سایت جدید داخلش است.</dd>
					<dt>هاست</dt><dd>جایی که سایت شما روی اینترنت قرار می‌گیرد؛ همان سرویسی که برایش پول می‌دهید.</dd>
					<dt>public_html</dt><dd>پوشه‌ی اصلی سایت روی بیشتر هاست‌ها. فایل‌های جدید را باید داخل آن بریزید.</dd>
				</dl>
			</details>

			<ol class="pts-steps">
				<li class="is-active" data-step="1">۱ · انتخاب</li>
				<li data-step="2">۲ · کپی‌گیری</li>
				<li data-step="3">۳ · دانلود</li>
			</ol>

			<form id="pts-form" onsubmit="return false">

				<div class="pts-card">
					<h2>۱) چه چیزی کپی شود؟</h2>
					<p class="pts-lead">اگر نمی‌دانید، همین حالت را تغییر ندهید.</p>
					<div class="pts-chips">
						<?php
						foreach ( $types as $slug => $obj ) {
							printf(
								'<label class="pts-chip"><input type="checkbox" name="types[]" value="%1$s" data-count="%2$d"%3$s><span>%4$s</span><em>%2$d</em></label>',
								esc_attr( $slug ),
								(int) $counts[ $slug ],
								checked( in_array( $slug, $pt_chk, true ), true, false ),
								esc_html( $obj->labels->name )
							);
						}
						?>
					</div>
					<?php $this->opt_row( 'include_home', true, 'صفحه‌ی اول سایت', 'همان صفحه‌ای که با آدرس اصلی سایت باز می‌شود.' ); ?>
					<details class="pts-details" <?php echo $sel ? 'open' : ''; ?>>
						<summary>فقط چند صفحه‌ی مشخص را می‌خواهم (اختیاری)</summary>
						<select id="pts-pages" name="pages[]" multiple size="7">
							<?php
							foreach ( $pages as $p ) {
								printf(
									'<option value="%d"%s>%s</option>',
									(int) $p->ID,
									selected( $sel, $p->ID, false ),
									esc_html( ( $p->post_title ? $p->post_title : '(بدون عنوان)' ) . ' — ' . $p->post_status )
								);
							}
							?>
						</select>
						<small>برای انتخاب چند مورد، کلید Ctrl را نگه دارید و کلیک کنید. اگر اینجا چیزی انتخاب کنید، گزینه‌های بالا نادیده گرفته می‌شوند.</small>
					</details>
				</div>

				<div class="pts-card">
					<h2>۲) چه امکاناتی در نسخه‌ی جدید کار کند؟</h2>
					<p class="pts-lead">پیشنهاد: همه روشن بمانند.</p>
					<?php
					$this->opt_row( 'forms', true, 'فرم‌های تماس کار کنند', 'پیامی که بازدیدکننده‌ها از فرم‌های سایت می‌فرستند به ایمیل شما می‌رسد.' );
					$this->field_row( 'forms', 'pts-email', 'email', 'email', 'پیام‌ها به کدام ایمیل برسد؟', 'ایمیل خودتان را بنویسید.', $val( 'email', (string) get_option( 'admin_email' ) ) );
					$this->opt_row( 'search', true, 'جستجوی سایت کار کند', 'کادر جستجو بدون نیاز به وردپرس کار می‌کند.' );
					if ( $woo ) {
						$this->opt_row( 'shop', true, 'فروشگاه کار کند (ووکامرس)', 'سبد خرید و ثبت سفارش کار می‌کند. سفارش‌ها به ایمیل شما می‌رسند و در یک پنل ساده هم دیده می‌شوند.' );
					}
					$this->opt_row( 'deploy', true, 'برای انتشار روی هاست آماده شود', 'صفحه‌ی «پیدا نشد» و فایل‌های لازم برای هاست هم ساخته می‌شود.' );
					?>
				</div>

				<details class="pts-card pts-adv">
					<summary>⚙️ تنظیمات پیشرفته <small>(لازم نیست به این‌ها دست بزنید)</small></summary>
					<?php
					$this->opt_row( 'archives', false, 'دسته‌بندی‌ها و برچسب‌ها هم کپی شوند', 'صفحه‌های فهرست دسته‌ها و برچسب‌ها (مثلاً دسته‌های محصول) هم ساخته می‌شود.' );
					$this->opt_row( 'external', true, 'فایل‌هایی که از سایت‌های دیگر می‌آیند هم ذخیره شوند', 'مثل فونت‌های گوگل. با این کار نسخه‌ی جدید به سایت دیگری وابسته نمی‌ماند.' );
					$this->opt_row( 'clean', true, 'چیزهای اضافه‌ی وردپرس حذف شوند', 'کدهایی که فقط به کار خود وردپرس می‌آیند و در نسخه‌ی جدید لازم نیستند.' );
					$this->opt_row( 'minify', false, 'حجم فایل‌ها کمتر شود', 'فاصله‌ها و توضیحات اضافه‌ی کدها پاک می‌شود. ظاهر سایت تغییر نمی‌کند.' );
					$this->opt_row( 'strip_js', false, 'همه‌ی اسکریپت‌ها حذف شوند (فقط برای سایت‌های ساده)', 'سایت کاملاً ثابت می‌شود، اما منو، اسلایدر و انیمیشن‌ها کار نمی‌کنند.' );
					$this->opt_row( 'index_html', false, 'لینک‌ها با index.html تمام شوند', 'فقط اگر می‌خواهید نسخه‌ی جدید را با دوبار کلیک روی فایل، روی کامپیوتر خودتان باز کنید. برای هاست لازم نیست.' );
					$this->field_row( '', 'pts-domain', 'domain', 'url', 'آدرس نهایی سایت (اگر می‌دانید)', 'مثلاً https://example.com. اگر خالی بگذارید مشکلی نیست.', $val( 'domain' ), 'placeholder="https://example.com"' );
					if ( $woo ) {
						$this->field_row( 'shop', 'pts-ship-flat', 'ship_flat', 'number', 'هزینه‌ی ارسال ثابت', 'مبلغ ارسال برای هر سفارش. عدد ۰ یعنی رایگان.', $val( 'ship_flat', '0' ), 'min="0" step="any"' );
						$this->field_row( 'shop', 'pts-ship-free', 'ship_free', 'number', 'ارسال رایگان از چه مبلغی؟', 'اگر جمع خرید از این مبلغ بیشتر شد، ارسال رایگان می‌شود. ۰ یعنی این قابلیت خاموش است.', $val( 'ship_free', '0' ), 'min="0" step="any"' );
						$this->field_row( 'shop', 'pts-merchant', 'merchant', 'text', 'مرچنت‌کد زرین‌پال', 'فقط اگر پرداخت آنلاین می‌خواهید. خالی بماند، فقط «ثبت سفارش» فعال است.', '', 'placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"' );
						echo '<p class="pts-note">مالیات، کد تخفیف و حساب کاربری مشتری‌ها در نسخه‌ی جدید پشتیبانی نمی‌شود.</p>';
					}
					?>
				</details>

				<div class="pts-card">
					<h2>🩺 مطمئن نیستید همه‌چیز درست است؟</h2>
					<p class="pts-note" style="margin-top:0">با این دکمه چند چیز را بررسی می‌کنیم؛ مثلاً اینکه سرور شما می‌تواند سایت خودش را ببیند. اگر همه‌ی موارد سبز بود یعنی آماده‌اید. اگر قرمزی دیدید، توضیح کنارش می‌گوید چه کار کنید.</p>
					<p><button type="button" class="button" id="pts-diag">بررسی کن</button></p>
					<ul class="pts-diag" id="pts-diag-out"></ul>
				</div>

				<div class="pts-actions">
					<div class="pts-summary"><span id="pts-estimate">—</span></div>
					<div>
						<button type="button" class="button" id="pts-cancel" style="display:none">لغو</button>
						<button type="submit" class="button button-primary button-hero" id="pts-start">شروع کن و فایل ZIP را بساز</button>
					</div>
				</div>
			</form>

			<div id="pts-progress" class="pts-card" style="display:none">
				<h2>⏳ در حال کپی گرفتن از سایت...</h2>
				<p class="pts-lead">لطفاً این صفحه را نبندید. برای سایت‌های بزرگ ممکن است چند دقیقه طول بکشد.</p>
				<div class="pts-track"><div class="pts-fill" id="pts-bar"></div></div>
				<div class="pts-meta">
					<span id="pts-label"></span>
					<span><b id="pts-percent">0%</b> · <span id="pts-elapsed">0:00</span></span>
				</div>
				<details class="pts-tech" id="pts-tech">
					<summary>نمایش جزئیات فنی (لازم نیست نگاه کنید)</summary>
					<div class="pts-log" id="pts-log"></div>
				</details>
			</div>

			<div id="pts-result" class="pts-card pts-result" style="display:none">
				<h2>✅ نسخه‌ی جدید آماده شد</h2>
				<div class="pts-tiles">
					<div><b id="pts-r-pages">0</b><span>صفحه کپی شد</span></div>
					<div><b id="pts-r-assets">0</b><span>تصویر و فایل ذخیره شد</span></div>
					<div><b id="pts-r-forms">0</b><span>فرم فعال شد</span></div>
					<div><b id="pts-r-errors">0</b><span>مورد دارای مشکل</span></div>
				</div>
				<p><a class="button button-primary button-hero" id="pts-dl" href="#">دانلود فایل ZIP</a></p>
				<div class="pts-next">
					<b>حالا چه کار کنم؟</b>
					<ol>
						<li>فایل ZIP دانلودشده را باز کنید (روی آن کلیک راست کنید و Extract را بزنید).</li>
						<li>همه‌ی فایل‌های بیرون‌آمده را داخل پوشه‌ی اصلی هاست (معمولاً <code>public_html</code>) آپلود کنید.</li>
						<li>سایت را باز کنید و یک بار فرم تماس یا خرید را امتحان کنید.</li>
					</ol>
				</div>
				<div id="pts-r-extra" class="pts-note" style="display:none;margin:0 0 14px"></div>
				<div id="pts-r-admin" class="pts-note" style="display:none;margin:0 0 14px">
					<b>پنل سفارش‌ها و پیام‌ها:</b> بعد از آپلود، از آدرس <code dir="ltr">/backend/admin.php</code> باز می‌شود.
					رمز ورود (فقط همین یک‌بار نشان داده می‌شود، همین الان یادداشتش کنید):
					<code id="pts-admin-pass" dir="ltr" style="font-size:15px;user-select:all"></code>
				</div>
				<p class="pts-note">دانلود خودکار شروع می‌شود. اگر شروع نشد، دکمه‌ی بالا را بزنید. این دکمه فقط یک‌بار کار می‌کند. اگر مورد دارای مشکل دیدید، توضیحش در فایل <code>export-report.txt</code> داخل ZIP است.</p>
			</div>

		</div>
		<?php
	}

	/* ================================================================== *
	 * AJAX: start / step / finish / download
	 * ================================================================== */

	private function guard() {
		check_ajax_referer( 'pts_ajax' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'دسترسی غیرمجاز', 403 );
		}
	}

	public function ajax_start() {
		$this->guard();
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_send_json_error( 'افزونه‌ی ZipArchive روی PHP سرور فعال نیست.' );
		}

		$allowed = array_diff( array_keys( get_post_types( [ 'public' => true ] ) ), [ 'attachment' ] );
		$types   = isset( $_POST['types'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['types'] ) ), $allowed ) ) : [];
		$ids     = isset( $_POST['pages'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['pages'] ) ) ) ) : [];
		$home    = ! empty( $_POST['include_home'] );
		if ( ! $types && ! $ids && ! $home ) {
			wp_send_json_error( 'هیچ محتوایی برای خروجی انتخاب نشده است.' );
		}

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$this->opt = [
			'external'   => ! empty( $_POST['external'] ),
			'clean'      => ! empty( $_POST['clean'] ),
			'strip_js'   => ! empty( $_POST['strip_js'] ),
			'index_html' => ! empty( $_POST['index_html'] ),
			'forms'      => ! empty( $_POST['forms'] ),
			'search'     => ! empty( $_POST['search'] ),
			'email'      => $email ? $email : get_option( 'admin_email' ),
			'archives'   => ! empty( $_POST['archives'] ),
			'deploy'     => ! empty( $_POST['deploy'] ),
			'minify'     => ! empty( $_POST['minify'] ),
			'shop'       => ! empty( $_POST['shop'] ) && function_exists( 'wc_get_page_id' ),
			'ship_flat'  => max( 0, (float) wp_unslash( $_POST['ship_flat'] ?? 0 ) ),
			'ship_free'  => max( 0, (float) wp_unslash( $_POST['ship_free'] ?? 0 ) ),
			'merchant'   => substr( (string) preg_replace( '~[^A-Za-z0-9-]~', '', (string) wp_unslash( $_POST['merchant'] ?? '' ) ), 0, 40 ),
			'domain'     => untrailingslashit( esc_url_raw( trim( wp_unslash( $_POST['domain'] ?? '' ) ) ) ),
		];
		// Remember the choices for next time (the Zarinpal merchant code is deliberately not stored).
		update_user_meta( get_current_user_id(), 'pts_last_opts', [
			'types'        => $types,
			'include_home' => $home,
			'external'     => $this->opt['external'],
			'clean'        => $this->opt['clean'],
			'strip_js'     => $this->opt['strip_js'],
			'index_html'   => $this->opt['index_html'],
			'forms'        => $this->opt['forms'],
			'search'       => $this->opt['search'],
			'archives'     => $this->opt['archives'],
			'deploy'       => $this->opt['deploy'],
			'minify'       => $this->opt['minify'],
			'shop'         => $this->opt['shop'],
			'email'        => $this->opt['email'],
			'domain'       => $this->opt['domain'],
			'ship_flat'    => $this->opt['ship_flat'],
			'ship_free'    => $this->opt['ship_free'],
		] );

		$this->release_session();
		// Preflight: the server must be able to request its own front page (loopback).
		$probe = $this->fetch_page( home_url( '/' ), 20 );
		if ( is_wp_error( $probe ) ) {
			wp_send_json_error(
				'افزونه برای کپی گرفتن باید بتواند خودِ سایت شما را باز کند، اما نتوانست (' . $probe->get_error_message() . '). ' .
				'معمولاً علتش یکی از این‌هاست: سایت پشت Cloudflare یا آروان‌کلود است، روی سایت رمز گذاشته‌اید، «حالت تعمیر» روشن است، یا فایروال هاست درخواست‌های داخلی را می‌بندد. ' .
				'دکمه‌ی «بررسی کن» پایین همین صفحه جزئیات بیشتری نشان می‌دهد.'
			);
		}

		$this->cleanup_old();
		$this->job     = wp_generate_password( 16, false, false );
		$this->job_dir = $this->jobs_base() . '/' . $this->job;
		$this->out     = $this->job_dir . '/site';
		if ( ! wp_mkdir_p( $this->out ) ) {
			wp_send_json_error( 'ساخت پوشه‌ی موقت در uploads ممکن نشد.' );
		}
		$this->home = untrailingslashit( home_url() );
		$this->map  = [];
		$this->used = [];
		$this->log  = [];

		list( $pages, $index ) = $this->collect_pages( $types, $ids, $home );
		if ( ! $pages ) {
			wp_send_json_error( 'صفحه‌ای برای خروجی پیدا نشد.' );
		}
		$this->st = [
			'user'      => get_current_user_id(),
			'pages'     => $pages,
			'index'     => $index,
			'done'      => 0,
			'search'    => [],
			'forms'     => 0,
			'forms_js'  => false,
			'search_js' => false,
			'queue'     => [],
			'qpos'      => 0,
			'failed'    => [],
			'ok'        => 0,
		];
		$this->save();
		wp_send_json_success( [ 'job' => $this->job, 'total' => count( $pages ) ] );
	}

	private function budget() {
		return defined( 'PTS_BUDGET' ) ? (float) PTS_BUDGET : self::BUDGET;
	}

	private function release_session() {
		if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close(); // avoid PHP-session lock deadlocks with our own loopback requests
		}
	}

	private function shop_pending() {
		return ! empty( $this->opt['shop'] ) && ! empty( $this->st['shop_js'] ) && empty( $this->st['shop_planned'] ) && function_exists( 'wc_get_products' );
	}

	public function ajax_step() {
		$this->guard();
		$this->release_session();
		if ( ! $this->load( $_POST['job'] ?? '' ) ) { // phpcs:ignore
			wp_send_json_error( 'کار نامعتبر است یا منقضی شده.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors
		@set_time_limit( 120 );

		// One step = a bounded slice of work (pages, then assets, then the shop catalog),
		// so a single AJAX request never runs long enough to hit a server timeout.
		$t0    = microtime( true );
		$msgs  = [];
		$units = 0;
		while ( 0 === $units || ( microtime( true ) - $t0 ) < $this->budget() ) {
			if ( $this->st['done'] < count( $this->st['pages'] ) ) {
				$page   = $this->st['pages'][ $this->st['done'] ];
				$res    = $this->export_page( $page );
				$msgs[] = true === $res ? '✓ ' . $page['out'] : '✗ ' . $page['out'] . ' — ' . $res;
				$this->st['done']++;
			} elseif ( $this->st['qpos'] < count( $this->st['queue'] ) ) {
				$err = $this->run_asset( $this->st['queue'][ $this->st['qpos'] ] );
				if ( '' !== $err ) {
					$msgs[] = '✗ ' . $err;
				}
				$this->st['qpos']++;
			} elseif ( $this->shop_pending() ) {
				$this->plan_shop();
				$msgs[] = '✓ catalog.json (' . (int) $this->st['products'] . ' products)';
			} else {
				break;
			}
			$units++;
		}

		$finished = $this->st['done'] >= count( $this->st['pages'] )
			&& $this->st['qpos'] >= count( $this->st['queue'] )
			&& ! $this->shop_pending();
		$this->save();
		wp_send_json_success( [
			'done'         => $this->st['done'],
			'total'        => count( $this->st['pages'] ),
			'assets_done'  => $this->st['qpos'],
			'assets_total' => count( $this->st['queue'] ),
			'msgs'         => $msgs,
			'finished'     => $finished,
		] );
	}

	public function ajax_diag() {
		$this->guard();
		$this->release_session();
		$rows = [];
		$add  = function ( $label, $status, $detail ) use ( &$rows ) {
			$rows[] = [ 'label' => $label, 'status' => $status, 'detail' => $detail ];
		};

		$php_ok = version_compare( PHP_VERSION, '7.4', '>=' );
		$add( 'برنامه‌ی سرور (PHP)', $php_ok ? 'ok' : 'bad', 'نسخه ' . PHP_VERSION . ( $php_ok ? ' — مناسب است' : ' — قدیمی است؛ از پشتیبانی هاست بخواهید به نسخه‌ی ۷٫۴ یا بالاتر ارتقا بدهد' ) );

		$zip = class_exists( 'ZipArchive' );
		$add( 'ساخت فایل ZIP', $zip ? 'ok' : 'bad', $zip ? 'سرور می‌تواند ZIP بسازد' : 'سرور نمی‌تواند ZIP بسازد؛ از پشتیبانی هاست بخواهید قابلیت «ZipArchive» را فعال کند' );

		$curl = function_exists( 'curl_init' );
		$add( 'دانلود فایل‌ها', $curl ? 'ok' : 'warn', $curl ? 'مشکلی نیست' : 'ممکن است دانلود فایل‌ها کند یا ناپایدار باشد' );

		$mem_s = (string) ini_get( 'memory_limit' );
		$mem   = '-1' === $mem_s ? -1 : (int) wp_convert_hr_to_bytes( $mem_s );
		$mem_ok = ( -1 === $mem || $mem >= 134217728 );
		$add( 'حافظه‌ی سرور', $mem_ok ? 'ok' : ( $mem >= 67108864 ? 'warn' : 'bad' ), ( -1 === $mem ? 'نامحدود' : $mem_s ) . ( $mem_ok ? ' — مناسب است' : ' — کم است؛ برای سایت‌های بزرگ ممکن است مشکل بسازد' ) );

		$t = (int) ini_get( 'max_execution_time' );
		$t_ok = ( 0 === $t || $t >= 30 );
		$add( 'مدت‌زمان مجاز برای هر کار', $t_ok ? 'ok' : ( $t >= 20 ? 'warn' : 'bad' ), ( 0 === $t ? 'نامحدود' : $t . ' ثانیه' ) . ( $t_ok ? ' — مناسب است' : ' — کم است؛ از پشتیبانی هاست بخواهید بیشتر کنند' ) );

		$base = $this->jobs_base();
		$test = $base . '/.write-test-' . wp_generate_password( 6, false, false );
		$can  = false !== @file_put_contents( $test, 'x' );
		if ( $can ) {
			@unlink( $test );
		}
		$add( 'ذخیره‌ی فایل‌های موقت', $can ? 'ok' : 'bad', $can ? 'مشکلی نیست' : 'افزونه نمی‌تواند فایل موقت بسازد؛ دسترسی پوشه‌ی wp-content/uploads را بررسی کنید' );

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $base ) : false;
		if ( false !== $free ) {
			$add( 'فضای خالی هاست', $free >= 209715200 ? 'ok' : 'warn', size_format( $free ) . ( $free >= 209715200 ? ' — مناسب است' : ' — کم است؛ برای سایت‌های بزرگ ممکن است کافی نباشد' ) );
		}

		$t0   = microtime( true );
		$home = $this->fetch_page( home_url( '/' ), 20 );
		$dt   = round( microtime( true ) - $t0, 1 );
		if ( is_wp_error( $home ) ) {
			$add( 'سرور می‌تواند سایت خودش را ببیند', 'bad', 'نه (' . $home->get_error_message() . '). اگر سایت پشت Cloudflare یا آروان‌کلود است، رمز دارد یا در «حالت تعمیر» است، کپی گرفتن ممکن نیست' );
		} else {
			$maint = false !== stripos( $home, 'maintenance' ) && strlen( $home ) < 20000;
			$ok    = $dt < 6 && ! $maint;
			$add( 'سرور می‌تواند سایت خودش را ببیند', $ok ? 'ok' : 'warn', 'بله، در ' . $dt . ' ثانیه' . ( $maint ? ' — اما شبیه صفحه‌ی «حالت تعمیر» است؛ آن را برای مدیرها خاموش کنید' : ( $dt >= 6 ? ' — ولی کند است؛ کپی گرفتن طول می‌کشد' : '' ) ) );
		}

		$active = implode( ' ', array_map( 'strval', (array) get_option( 'active_plugins', [] ) ) );
		$risky  = [
			'wp-rocket'              => 'WP Rocket',
			'maintenance'            => 'Maintenance',
			'all-in-one-wp-security' => 'All In One WP Security',
			'wordfence'              => 'Wordfence',
			'better-wp-security'     => 'iThemes Security',
			'sucuri'                 => 'Sucuri',
			'wps-hide-login'         => 'WPS Hide Login',
		];
		$found = [];
		foreach ( $risky as $slug => $name ) {
			if ( false !== stripos( $active, $slug ) ) {
				$found[] = $name;
			}
		}
		$add( 'افزونه‌هایی که ممکن است مزاحم شوند', $found ? 'warn' : 'ok', $found ? implode( '، ', $found ) . ' — اگر کپی گرفتن خطا داد، در تنظیمات این افزونه‌ها اجازه بدهید سایت خودش را ببیند' : 'موردی پیدا نشد' );

		if ( function_exists( 'wc_get_page_id' ) ) {
			$c = wp_count_posts( 'product' );
			$add( 'فروشگاه (ووکامرس)', 'info', 'فعال است — ' . ( isset( $c->publish ) ? (int) $c->publish : 0 ) . ' محصول منتشرشده' );
		}
		wp_send_json_success( [ 'rows' => $rows ] );
	}

	public function ajax_finish() {
		$this->guard();
		$this->release_session();
		if ( ! $this->load( $_POST['job'] ?? '' ) ) { // phpcs:ignore
			wp_send_json_error( 'کار نامعتبر است یا منقضی شده.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors
		@set_time_limit( 300 );

		if ( empty( $this->st['ok'] ) ) {
			$why = '';
			foreach ( $this->log as $l ) {
				if ( 0 === strpos( $l, 'PAGE FAILED' ) ) {
					$why = ' ' . $l;
					break;
				}
			}
			wp_send_json_error( 'هیچ صفحه‌ای با موفقیت دریافت نشد.' . $why );
		}

		$this->repair_failed();
		$this->write_extras();
		$this->save();
		$zip = $this->zip_site();
		if ( is_wp_error( $zip ) ) {
			wp_send_json_error( $zip->get_error_message() );
		}
		$url = add_query_arg(
			[
				'action'   => 'pts_download',
				'job'      => $this->job,
				'_wpnonce' => wp_create_nonce( 'pts_download_' . $this->job ),
			],
			admin_url( 'admin-post.php' )
		);
		wp_send_json_success( [
			'url'    => $url,
			'forms'  => (int) $this->st['forms'],
			'assets' => count( $this->map ) - count( $this->st['failed'] ),
			'failed' => count( $this->log ),
			'admin_password' => $this->admin_pass,
			'unlinked' => count( (array) ( $this->st['unlinked'] ?? [] ) ),
			'saved'    => (int) ( $this->st['saved'] ?? 0 ),
		] );
	}

	/** Failed downloads: point references back at the original absolute URL instead of a missing local file. */
	private function repair_failed() {
		if ( empty( $this->st['failed'] ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->out, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() || ! preg_match( '~\.(?:html?|css)$~i', $f->getFilename() ) ) {
				continue;
			}
			$orig = (string) file_get_contents( $f->getPathname() );
			$c    = $orig;
			foreach ( $this->st['failed'] as $rel => $abs ) {
				$esc_abs = str_replace( '/', '\\/', $abs );
				$esc_rel = str_replace( '/', '\\/', $rel );
				$c       = $this->rx( '~(?:\.\./)*' . preg_quote( $rel, '~' ) . '~', function () use ( $abs ) {
					return $abs;
				}, $c );
				$c       = $this->rx( '~(?:\.\.\\\\/)*' . preg_quote( $esc_rel, '~' ) . '~', function () use ( $esc_abs ) {
					return $esc_abs;
				}, $c );
			}
			if ( $c !== $orig ) {
				file_put_contents( $f->getPathname(), $c );
			}
		}
	}

	public function download_zip() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز' );
		}
		$job = isset( $_GET['job'] ) ? preg_replace( '~[^A-Za-z0-9]~', '', wp_unslash( $_GET['job'] ) ) : ''; // phpcs:ignore
		check_admin_referer( 'pts_download_' . $job );
		if ( ! $this->load( $job ) ) {
			wp_die( 'فایل منقضی شده است. دوباره خروجی بگیرید.' );
		}
		$zip = $this->job_dir . '/export.zip';
		if ( ! is_file( $zip ) ) {
			wp_die( 'فایل ZIP پیدا نشد.' );
		}
		$name = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-static.zip';
		nocache_headers();
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $zip ) );
		readfile( $zip );
		$this->rrmdir( $this->job_dir );
		exit;
	}

	/* ================================================================== *
	 * Job storage
	 * ================================================================== */

	private function jobs_base() {
		$u    = wp_upload_dir();
		$base = $u['basedir'] . '/pts-jobs';
		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
			file_put_contents( $base . '/index.html', '' );
			file_put_contents( $base . '/.htaccess', "Require all denied\n" );
		}
		return $base;
	}

	private function cleanup_old() {
		foreach ( (array) glob( $this->jobs_base() . '/*', GLOB_ONLYDIR ) as $d ) {
			if ( filemtime( $d ) < time() - DAY_IN_SECONDS ) {
				$this->rrmdir( $d );
			}
		}
	}

	private function load( $job ) {
		$job = preg_replace( '~[^A-Za-z0-9]~', '', (string) wp_unslash( $job ) );
		if ( 16 !== strlen( $job ) ) {
			return false;
		}
		$dir  = $this->jobs_base() . '/' . $job;
		$file = $dir . '/state.json';
		if ( ! is_file( $file ) ) {
			return false;
		}
		$st = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $st ) || (int) ( $st['user'] ?? 0 ) !== get_current_user_id() ) {
			return false;
		}
		$this->job     = $job;
		$this->job_dir = $dir;
		$this->out     = $dir . '/site';
		$this->opt     = $st['opt'] ?? [];
		$this->map     = $st['map'] ?? [];
		$this->used    = $st['used'] ?? [];
		$this->log     = $st['log'] ?? [];
		$this->st      = $st;
		$this->home    = untrailingslashit( home_url() );
		return true;
	}

	private function save() {
		$this->st['opt']  = $this->opt;
		$this->st['map']  = $this->map;
		$this->st['used'] = $this->used;
		$this->st['log']  = $this->log;
		file_put_contents( $this->job_dir . '/state.json', wp_json_encode( $this->st, JSON_UNESCAPED_UNICODE ) );
	}

	/* ================================================================== *
	 * Page list
	 * ================================================================== */

	private function collect_pages( array $types, array $ids, $with_home ) {
		$pages = [];
		$index = [];
		$add   = function ( $url, $id = 0, $role = '' ) use ( &$pages, &$index ) {
			$out = $this->url_to_out( $url, $id );
			if ( ! isset( $pages[ $out ] ) ) {
				$pages[ $out ]                   = [ 'url' => $url, 'out' => $out ];
				$index[ $this->url_key( $url ) ] = $out;
			}
			if ( $role ) {
				$pages[ $out ]['role'] = $role;
			}
		};

		// WooCommerce: cart/checkout get replaced by static versions, my-account is skipped.
		$woo     = ! empty( $this->opt['shop'] ) && function_exists( 'wc_get_page_id' );
		$cart    = 0;
		$checkout = 0;
		$account = 0;
		$shop    = 0;
		if ( $woo ) {
			$cart     = (int) wc_get_page_id( 'cart' );
			$checkout = (int) wc_get_page_id( 'checkout' );
			$account  = (int) wc_get_page_id( 'myaccount' );
			$shop     = (int) wc_get_page_id( 'shop' );
		}

		if ( $with_home ) {
			$add( home_url( '/' ) );
		}
		if ( $ids ) {
			$posts = get_posts( [
				'post_type'   => 'any',
				'post__in'    => $ids,
				'post_status' => [ 'publish', 'draft', 'private', 'pending', 'future' ],
				'numberposts' => -1,
				'orderby'     => 'post__in',
			] );
		} elseif ( $types ) {
			$posts = get_posts( [
				'post_type'    => $types,
				'post_status'  => 'publish',
				'numberposts'  => -1,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'has_password' => false,
			] );
		} else {
			$posts = [];
		}
		foreach ( $posts as $p ) {
			if ( $woo && (int) $p->ID === $account ) {
				continue;
			}
			$role = '';
			if ( $woo ) {
				$role = (int) $p->ID === $cart ? 'cart' : ( (int) $p->ID === $checkout ? 'checkout' : '' );
			}
			$add( get_permalink( $p ), $p->ID, $role );
		}

		if ( $woo ) {
			foreach ( [ 'cart' => $cart, 'checkout' => $checkout, 'shop' => $shop ] as $role => $pid ) {
				if ( $pid > 0 && 'publish' === get_post_status( $pid ) ) {
					$add( get_permalink( $pid ), $pid, 'shop' === $role ? '' : $role );
				}
			}
		}

		// Category / tag / product-category archives (pagination is discovered while crawling).
		if ( ! empty( $this->opt['archives'] ) ) {
			$tax = array_diff( array_keys( get_taxonomies( [ 'public' => true ] ) ), [ 'post_format' ] );
			if ( $tax ) {
				$terms = get_terms( [ 'taxonomy' => array_values( $tax ), 'hide_empty' => true ] );
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $t ) {
						$link = get_term_link( $t );
						if ( ! is_wp_error( $link ) ) {
							$add( $link );
						}
					}
				}
			}
		}
		if ( ! empty( $this->opt['deploy'] ) ) {
			// A themed 404 page for static hosts (not part of the link index).
			$pages['404.html'] = [ 'url' => home_url( '/pts-404-' . wp_generate_password( 8, false, false ) . '/' ), 'out' => '404.html', 'role' => '404' ];
		}
		return [ array_values( $pages ), $index ];
	}

	private function url_to_out( $url, $id = 0 ) {
		$p = wp_parse_url( $url );
		if ( ! empty( $p['query'] ) ) { // plain permalinks (?p=12)
			return ( $id ? 'page-' . $id : 'page-' . substr( md5( $url ), 0, 6 ) ) . '/index.html';
		}
		$hp   = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = rawurldecode( (string) ( $p['path'] ?? '/' ) );
		if ( '' !== $hp && 0 === strpos( $path, $hp ) ) {
			$path = substr( $path, strlen( $hp ) );
		}
		$segs = [];
		foreach ( explode( '/', trim( $path, '/' ) ) as $s ) {
			$s = preg_replace( '~[\x00-\x1f<>:"|?*\\\\]~u', '', $s ) ?? $s;
			if ( '' === $s || '.' === $s || '..' === $s ) {
				continue;
			}
			$segs[] = $s;
		}
		if ( ! $segs ) {
			return 'index.html';
		}
		if ( preg_match( '~\.html?$~i', end( $segs ) ) ) {
			return implode( '/', $segs );
		}
		return implode( '/', $segs ) . '/index.html';
	}

	private function url_key( $url ) {
		$p = wp_parse_url( $url );
		$k = strtolower( (string) ( $p['host'] ?? '' ) ) . rtrim( rawurldecode( (string) ( $p['path'] ?? '' ) ), '/' );
		if ( ! empty( $p['query'] ) ) {
			$k .= '?' . $p['query'];
		}
		return $k;
	}

	private function lookup( $abs ) {
		$p = wp_parse_url( $abs );
		if ( empty( $p['host'] ) ) {
			return null;
		}
		if ( strtolower( $p['host'] ) !== strtolower( (string) wp_parse_url( $this->home, PHP_URL_HOST ) ) ) {
			return null;
		}
		$k = $this->url_key( $abs );
		if ( isset( $this->st['index'][ $k ] ) ) {
			return $this->st['index'][ $k ];
		}
		$k2 = $this->url_key( strtok( $abs, '?' ) );
		return $this->st['index'][ $k2 ] ?? null;
	}

	/* ================================================================== *
	 * One page
	 * ================================================================== */

	private function export_page( $page ) {
		$this->page_url = $page['url'];
		$this->cur_out  = $page['out'];
		$d              = dirname( $page['out'] );
		$this->cur_dir  = '.' === $d ? '' : $d;

		$is404 = '404' === ( $page['role'] ?? '' );
		$raw   = $this->fetch_page( $page['url'], 30, $is404 );
		if ( is_wp_error( $raw ) ) {
			if ( $is404 ) {
				return true; // optional page: the theme did not return a real 404
			}
			$this->log[] = 'PAGE FAILED ' . $page['url'] . ' — ' . $raw->get_error_message();
			return $raw->get_error_message();
		}

		$role = $page['role'] ?? '';
		if ( $is404 ) {
			$html = $this->rootify( $this->process_html( $raw ) );
			$html = preg_replace( '#</head>#i', '<meta name="robots" content="noindex">' . "\n" . '</head>', $html, 1 ) ?? $html;
		} else {
			if ( $role ) {
				$raw = $this->replace_shop_block( $raw, $role );
			} else {
				$this->collect_search( $raw );
			}
			$this->discover_pagination( $raw );
			$html = $this->process_html( $raw );
		}

		$full = $this->out . '/' . $page['out'];
		wp_mkdir_p( dirname( $full ) );
		file_put_contents( $full, $html );
		$this->st['ok'] = (int) ( $this->st['ok'] ?? 0 ) + 1;
		return true;
	}

	/** Replace the WooCommerce cart/checkout block with a mount point for pts-shop.js. */
	private function replace_shop_block( $html, $role ) {
		$root = '<div id="pts-' . $role . '-root" class="pts-shop-root"></div>';
		$re   = '#<div\b[^>]*\sclass=["\'](?:[^"\']*\s)?(?:woocommerce|wp-block-woocommerce-' . $role . ')(?:\s[^"\']*)?["\'][^>]*>#i';
		if ( ! preg_match( $re, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $this->insert_root( $html, $root );
		}
		$start = $m[0][1];
		$pos   = $start + strlen( $m[0][0] );
		$depth = 1;
		while ( $depth > 0 && preg_match( '#<(/?)div\b[^>]*>#i', $html, $t, PREG_OFFSET_CAPTURE, $pos ) ) {
			$depth += '' === $t[1][0] ? 1 : -1;
			$pos    = $t[0][1] + strlen( $t[0][0] );
		}
		if ( $depth > 0 ) {
			return $this->insert_root( $html, $root );
		}
		return substr( $html, 0, $start ) . $root . substr( $html, $pos );
	}

	private function insert_root( $html, $root ) {
		foreach ( [ '#<main\b[^>]*>#i', '#<body\b[^>]*>#i' ] as $re ) {
			if ( preg_match( $re, $html, $m, PREG_OFFSET_CAPTURE ) ) {
				return substr_replace( $html, $root, $m[0][1] + strlen( $m[0][0] ), 0 );
			}
		}
		return $html . $root;
	}

	/** Follow ".page-numbers" links so paginated archives (shop, categories, blog) are exported too. */
	private function discover_pagination( $raw ) {
		if ( false === strpos( $raw, 'page-numbers' ) || ! preg_match_all( '#<a\b[^>]*>#i', $raw, $m ) ) {
			return;
		}
		$home_host = strtolower( (string) wp_parse_url( $this->home, PHP_URL_HOST ) );
		foreach ( $m[0] as $tag ) {
			if ( ! preg_match( '#\sclass=["\'][^"\']*\bpage-numbers\b#i', $tag ) || ! preg_match( '#\shref=["\']([^"\']+)["\']#i', $tag, $h ) ) {
				continue;
			}
			$abs = $this->absolutize( html_entity_decode( $h[1], ENT_QUOTES ), $this->page_url );
			if ( ! $abs ) {
				continue;
			}
			$abs = (string) strtok( $abs, '#' );
			if ( strtolower( (string) wp_parse_url( $abs, PHP_URL_HOST ) ) !== $home_host ) {
				continue;
			}
			$this->add_page( $abs );
		}
	}

	private function add_page( $url ) {
		if ( count( $this->st['pages'] ) >= 3000 ) {
			return;
		}
		$k = $this->url_key( $url );
		if ( isset( $this->st['index'][ $k ] ) ) {
			return;
		}
		$out = $this->url_to_out( $url );
		foreach ( $this->st['pages'] as $p ) {
			if ( $p['out'] === $out ) {
				return;
			}
		}
		$this->st['pages'][]     = [ 'url' => $url, 'out' => $out ];
		$this->st['index'][ $k ] = $out;
	}

	/** Remove WooCommerce front-end scripts that talk to the (old) server. */
	private function strip_woo_scripts( $html ) {
		$html = preg_replace(
			'#<script\b[^>]*\ssrc=["\'][^"\']*/woocommerce/assets/js/frontend/(?:cart-fragments|add-to-cart|cart|checkout|address-i18n|country-select|credit-card-form|tokenization-form|add-payment-method|geolocation|lost-password|password-strength-meter)[^"\']*["\'][^>]*>\s*</script>\s*#i',
			'',
			$html
		) ?? $html;
		return $this->rx(
			'#<script\b(?![^>]*\ssrc=)[^>]*>(.*?)</script>\s*#is',
			function ( $m ) {
				return preg_match( '#wc_cart_fragments_params|wc_add_to_cart_params|wc_checkout_params|wc_cart_params|wc_address_i18n_params|wc_country_select_params#', $m[1] ) ? '' : $m[0];
			},
			$html
		);
	}

	private function fetch_page( $url, $timeout = 30, $accept_404 = false ) {
		$cookies = [];
		foreach ( $_COOKIE as $k => $v ) { // phpcs:ignore
			// Forward only WordPress login cookies (never PHP sessions or WooCommerce carts).
			if ( 0 === strpos( (string) $k, 'wordpress_' ) || 0 === strpos( (string) $k, 'wp-settings' ) ) {
				$cookies[] = new WP_Http_Cookie( [ 'name' => $k, 'value' => wp_unslash( $v ) ] );
			}
		}
		$res = wp_remote_get(
			add_query_arg( 'pts_export', '1', $url ),
			[
				'timeout'    => $timeout,
				'sslverify'  => false,
				'cookies'    => $cookies,
				'user-agent' => 'PageToStatic/2.3; ' . home_url(),
			]
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code && ! ( $accept_404 && 404 === $code ) ) {
			return new WP_Error( 'http', 'کد پاسخ: ' . $code );
		}
		return wp_remote_retrieve_body( $res );
	}

	private function collect_search( $raw ) {
		if ( empty( $this->opt['search'] ) ) {
			return;
		}
		$title = $this->cur_out;
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $raw, $m ) ) {
			$title = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
		}
		$body = $raw;
		if ( preg_match( '#<main\b[^>]*>(.*?)</main>#is', $raw, $mm ) ) {
			$body = $mm[1];
		} elseif ( preg_match( '#<body\b[^>]*>(.*?)</body>#is', $raw, $mm ) ) {
			$body = $mm[1];
		}
		foreach ( [ '#<(script|style|noscript|svg|template)\b.*?</\1>#is', '#<(header|footer|nav|aside)\b.*?</\1>#is' ] as $re ) {
			$body = preg_replace( $re, ' ', $body ) ?? $body;
		}
		$text = html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '~\s+~u', ' ', $text ) ?? $text );

		$href = $this->encode_path( $this->cur_out );
		if ( empty( $this->opt['index_html'] ) ) {
			$href = preg_replace( '~(^|/)index\.html$~', '$1', $href );
		}
		$this->st['search'][] = [ 't' => $title, 'u' => $href, 'x' => mb_substr( $text, 0, 3000 ) ];
	}

	/* ================================================================== *
	 * HTML processing
	 * ================================================================== */

	private function rx( $pattern, $cb, $subject ) {
		$r = preg_replace_callback( $pattern, $cb, $subject );
		return null === $r ? $subject : $r;
	}

	private function attr_map( $tag, array $attrs, callable $fn ) {
		foreach ( $attrs as $a ) {
			$tag = $this->rx(
				'#(\s' . preg_quote( $a, '#' ) . '\s*=\s*)(["\'])(.*?)\2#is',
				function ( $m ) use ( $fn ) {
					return $m[1] . $m[2] . $fn( $m[3] ) . $m[2];
				},
				$tag
			);
		}
		return $tag;
	}

	private function process_html( $html ) {
		$page        = $this->page_url;
		$cd          = $this->cur_dir;
		$this->flags = [ 'forms' => false, 'search' => false ];

		// Protect JSON-LD and social image metas from URL rewriting.
		$keep = [];
		$html = $this->rx(
			'#<script\b[^>]*type=["\']application/ld\+json["\'][^>]*>.*?</script>|<meta\b[^>]*(?:property|name)=["\'](?:og:image|og:image:secure_url|og:image:url|twitter:image)["\'][^>]*>#is',
			function ( $m ) use ( &$keep ) {
				$k          = '<!--PTSKEEP' . count( $keep ) . '-->';
				$keep[ $k ] = $m[0];
				return $k;
			},
			$html
		);

		if ( $this->opt['clean'] ) {
			$html = $this->clean( $html );
		}
		if ( $this->opt['strip_js'] ) {
			$html = preg_replace( '#<script\b[^>]*>.*?</script>\s*#is', '', $html ) ?? $html;
			$html = preg_replace( '#<link\b[^>]*\sas=["\']script["\'][^>]*>\s*#i', '', $html ) ?? $html;
		}

		if ( ! empty( $this->opt['shop'] ) && empty( $this->opt['strip_js'] ) ) {
			$html = $this->strip_woo_scripts( $html );
		}

		// <link>: stylesheets, icons, preloads.
		$html = $this->rx(
			'#<link\b[^>]*>#i',
			function ( $m ) use ( $page, $cd ) {
				$tag = $m[0];
				if ( ! preg_match( '#\srel\s*=\s*["\']?([^"\'>]+)#i', $tag, $r ) ) {
					return $tag;
				}
				$rel  = strtolower( trim( $r[1] ) );
				$as   = preg_match( '#\sas\s*=\s*["\']?([a-z]+)#i', $tag, $a ) ? strtolower( $a[1] ) : '';
				$type = null;
				if ( false !== strpos( $rel, 'stylesheet' ) ) {
					$type = 'css';
				} elseif ( preg_match( '#\b(icon|apple-touch-icon|mask-icon)\b#', $rel ) ) {
					$type = 'img';
				} elseif ( false !== strpos( $rel, 'preload' ) || false !== strpos( $rel, 'prefetch' ) ) {
					$type = [ 'style' => 'css', 'script' => 'js', 'font' => 'font', 'image' => 'img' ][ $as ] ?? null;
					if ( ! $type ) {
						return $tag;
					}
				} else {
					return $tag;
				}
				$tag = $this->attr_map( $tag, [ 'href' ], fn( $v ) => $this->local( $v, $type, $cd, $page ) );
				return preg_replace( '#\sintegrity=(["\']).*?\1#i', '', $tag );
			},
			$html
		);

		// <script src>
		$html = $this->rx(
			'#<script\b[^>]*\ssrc\s*=[^>]*>#i',
			function ( $m ) use ( $page, $cd ) {
				$tag = $this->attr_map( $m[0], [ 'src' ], fn( $v ) => $this->local( $v, 'js', $cd, $page ) );
				return preg_replace( '#\sintegrity=(["\']).*?\1#i', '', $tag );
			},
			$html
		);

		// Media tags.
		$html = $this->rx(
			'#<(img|source|video|audio|track|embed)\b[^>]*>#i',
			function ( $m ) use ( $page, $cd ) {
				$type = 'img' === strtolower( $m[1] ) ? 'img' : null;
				$tag  = $this->attr_map(
					$m[0],
					[ 'src', 'data-src', 'data-lazy-src', 'data-original', 'poster', 'data-poster' ],
					fn( $v ) => $this->local( $v, $type, $cd, $page )
				);
				return $this->attr_map(
					$tag,
					[ 'srcset', 'data-srcset', 'data-lazy-srcset' ],
					function ( $v ) use ( $page, $cd ) {
						$parts = preg_split( '#\s*,\s+#', trim( $v ) );
						foreach ( $parts as &$p ) {
							$bits    = preg_split( '#\s+#', trim( $p ), 2 );
							$bits[0] = $this->local( $bits[0], 'img', $cd, $page );
							$p       = implode( ' ', $bits );
						}
						return implode( ', ', $parts );
					}
				);
			},
			$html
		);

		// Links: other exported pages → relative; uploads files → local copies.
		$html = $this->rx(
			'#<a\b[^>]*\shref\s*=[^>]*>#i',
			function ( $m ) use ( $page, $cd ) {
				return $this->attr_map(
					$m[0],
					[ 'href' ],
					function ( $v ) use ( $page, $cd ) {
						$d    = html_entity_decode( $v, ENT_QUOTES );
						$link = $this->page_link( $d );
						if ( null !== $link ) {
							return str_replace( '"', '%22', $link );
						}
						if ( preg_match( '#/wp-content/uploads/[^?\#]+\.(pdf|docx?|xlsx?|zip|jpe?g|png|gif|webp|avif|svg|mp4)(?:[?\#].*)?$#i', $d ) ) {
							return $this->local( $v, null, $cd, $page );
						}
						return $v;
					}
				);
			},
			$html
		);

		// <style> blocks.
		$html = $this->rx(
			'#(<style\b[^>]*>)(.*?)(</style>)#is',
			function ( $m ) use ( $page, $cd ) {
				return $m[1] . $this->min_css( $this->process_css( $m[2], $page, $cd ) ) . $m[3];
			},
			$html
		);

		// style="" attributes containing url().
		$html = $this->rx(
			'#(\sstyle\s*=\s*)(["\'])([^"\']*url\([^"\']*?)\2#is',
			function ( $m ) use ( $page, $cd ) {
				$css = $this->process_css( html_entity_decode( $m[3], ENT_QUOTES ), $page, $cd );
				return $m[1] . $m[2] . htmlspecialchars( $css, ENT_QUOTES, 'UTF-8', false ) . $m[2];
			},
			$html
		);

		$html = $this->catch_all( $html );

		if ( ! empty( $this->opt['forms'] ) ) {
			$html = $this->inject_forms( $html );
		} elseif ( preg_match( '#<form\b[^>]*role=["\']search|<input\b[^>]*(?:name=["\']s["\']|type=["\']search["\'])#i', $html ) ) {
			$this->flags['search'] = true;
		}
		$html = $this->inject_scripts( $html );

		if ( $this->opt['domain'] ) {
			$html = $this->swap_domain( $html );
		}
		foreach ( $keep as $k => $v ) {
			$html = str_replace( $k, $this->opt['domain'] ? $this->swap_domain( $v ) : $v, $html );
		}
		return $this->min_html( $html );
	}

	/** Remember internal links that point to pages which were not exported. */
	private function note_unlinked( $abs ) {
		$p = wp_parse_url( $abs );
		if ( empty( $p['host'] ) || strtolower( $p['host'] ) !== strtolower( (string) wp_parse_url( $this->home, PHP_URL_HOST ) ) ) {
			return;
		}
		$path = (string) ( $p['path'] ?? '/' );
		if ( preg_match( '~^/(?:wp-|feed|xmlrpc|comments)|\.(?:xml|json|php|pdf|zip|jpe?g|png|gif|webp|avif|svg|css|js|mp4|docx?|xlsx?)$~i', $path ) ) {
			return;
		}
		$key = $p['host'] . $path;
		if ( isset( $this->st['unlinked'][ $key ] ) ) {
			$this->st['unlinked'][ $key ]['n']++;
		} elseif ( count( (array) ( $this->st['unlinked'] ?? [] ) ) < 200 ) {
			$this->st['unlinked'][ $key ] = [ 'n' => 1, 'from' => $this->cur_out ];
		}
	}

	/** Make relative references root-absolute: 404.html is served from any depth. */
	private function rootify( $html ) {
		$html = $this->rx(
			'#(\s(?:href|src|action|poster|data-src)\s*=\s*)(["\'])(.*?)\2#is',
			function ( $m ) {
				$v = $m[3];
				if ( '' === $v || preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//|/|\#|\?)~i', $v ) ) {
					return $m[0];
				}
				return $m[1] . $m[2] . '/' . preg_replace( '~^\./~', '', $v ) . $m[2];
			},
			$html
		);
		$html = $this->rx(
			'#(\ssrcset\s*=\s*)(["\'])(.*?)\2#is',
			function ( $m ) {
				return $m[1] . $m[2] . ( preg_replace( '~(^|,\s*)(?!/|https?:|data:)([^\s,]+)~', '$1/$2', $m[3] ) ?? $m[3] ) . $m[2];
			},
			$html
		);
		return preg_replace( '~url\((["\']?)(?!/|https?:|data:|\#)~i', 'url($1/', $html ) ?? $html;
	}

	private function note_saved( $before, $after ) {
		if ( $before > $after ) {
			$this->st['saved'] = (int) ( $this->st['saved'] ?? 0 ) + ( $before - $after );
		}
	}

	private function min_css( $css ) {
		if ( empty( $this->opt['minify'] ) ) {
			return $css;
		}
		$before = strlen( $css );
		$keep   = [];
		// Protect strings and url(...) so their content is never touched.
		$out = preg_replace_callback(
			'~"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|url\([^)]*\)~i',
			function ( $m ) use ( &$keep ) {
				$k          = "\x01" . count( $keep ) . "\x02";
				$keep[ $k ] = $m[0];
				return $k;
			},
			$css
		);
		if ( null === $out ) {
			return $css;
		}
		$out = preg_replace( '~/\*(?!\!).*?\*/~s', '', $out ) ?? $out;
		$out = preg_replace( '~\s+~', ' ', $out ) ?? $out;
		$out = preg_replace( '~\s*([{};,>])\s*~', '$1', $out ) ?? $out;
		$out = preg_replace( '~:\s+~', ':', $out ) ?? $out;
		$out = str_replace( ';}', '}', $out );
		$out = trim( strtr( $out, $keep ) );
		$this->note_saved( $before, strlen( $out ) );
		return $out;
	}

	private function min_html( $html ) {
		if ( empty( $this->opt['minify'] ) ) {
			return $html;
		}
		$before = strlen( $html );
		$keep   = [];
		$out    = preg_replace_callback(
			'#<(pre|textarea|script|style)\b.*?</\1>#is',
			function ( $m ) use ( &$keep ) {
				$k          = '<!--PTSMIN' . count( $keep ) . '-->';
				$keep[ $k ] = $m[0];
				return $k;
			},
			$html
		);
		if ( null === $out ) {
			return $html;
		}
		$out = preg_replace( '#<!--(?!\[if|<!\[endif|PTSMIN|PTSKEEP).*?-->#s', '', $out ) ?? $out;
		$out = preg_replace( '#[ \t]*\r?\n[ \t\r\n]*#', "\n", $out ) ?? $out;
		$out = trim( strtr( $out, $keep ) );
		$this->note_saved( $before, strlen( $out ) );
		return $out;
	}

	private function htaccess() {
		$nf = is_file( $this->out . '/404.html' ) ? "ErrorDocument 404 /404.html\n" : '';
		return "# Generated by Page to Static (Apache). Safe to edit.\nOptions -Indexes\nDirectoryIndex index.html index.php\n" . $nf . "
<IfModule mod_deflate.c>
AddOutputFilterByType DEFLATE text/html text/css text/plain text/xml application/javascript application/json image/svg+xml font/ttf font/otf
</IfModule>
<IfModule mod_expires.c>
ExpiresActive On
ExpiresByType text/html \"access plus 0 seconds\"
ExpiresByType text/css \"access plus 1 month\"
ExpiresByType application/javascript \"access plus 1 month\"
ExpiresByType image/jpeg \"access plus 6 months\"
ExpiresByType image/png \"access plus 6 months\"
ExpiresByType image/webp \"access plus 6 months\"
ExpiresByType image/svg+xml \"access plus 6 months\"
ExpiresByType font/woff2 \"access plus 1 year\"
ExpiresByType font/woff \"access plus 1 year\"
</IfModule>
<IfModule mod_headers.c>
Header set X-Content-Type-Options \"nosniff\"
Header set Referrer-Policy \"strict-origin-when-cross-origin\"
</IfModule>
";
	}

	private function clean( $html ) {
		$patterns = [
			'#<link\b[^>]*\brel=["\']?(?:EditURI|wlwmanifest|shortlink|pingback|https://api\.w\.org/)["\']?[^>]*>\s*#i',
			'#<link\b[^>]*\stype=["\'](?:application/(?:rss\+xml|atom\+xml|json\+oembed)|text/xml\+oembed)["\'][^>]*>\s*#i',
			'#<link\b[^>]*href=["\']//s\.w\.org/?["\'][^>]*>\s*#i',
			'#<meta\b[^>]*name=["\']generator["\'][^>]*>\s*#i',
			'#<script\b[^>]*>(?:(?!</script>).)*?_wpemojiSettings(?:(?!</script>).)*</script>\s*#is',
			'#<style\b[^>]*id=["\']wp-emoji-styles-inline-css["\'][^>]*>.*?</style>\s*#is',
			'#<style\b[^>]*id=["\']admin-bar-inline-css["\'][^>]*>.*?</style>\s*#is',
		];
		foreach ( $patterns as $p ) {
			$r = preg_replace( $p, '', $html );
			if ( null !== $r ) {
				$html = $r;
			}
		}
		return $html;
	}

	/**
	 * Catch-all for wp-content / wp-includes asset URLs anywhere in the HTML
	 * (inline JSON, data-settings, inline scripts), including JSON-escaped ones.
	 */
	private function catch_all( $html ) {
		$host = preg_quote( (string) wp_parse_url( $this->home, PHP_URL_HOST ), '#' );
		$re   = '#https?:(?:\\\\?/){2}' . $host . '((?:\\\\?/[^\\\\/\s"\'<>()&]+)+)#i';

		return $this->rx(
			$re,
			function ( $m ) {
				$url   = str_replace( '\\/', '/', $m[0] );
				$clean = strtok( $url, '?' );
				if ( ! preg_match( '~/wp-(content|includes)/.+\.(jpe?g|png|gif|webp|avif|svg|mp4|webm|woff2?|ttf|otf|eot|css|js)$~i', $clean ) ) {
					return $m[0];
				}
				$new = $this->local( $url, null, $this->cur_dir, $this->page_url );
				if ( $new === $url ) {
					return $m[0];
				}
				return false !== strpos( $m[0], '\\/' ) ? str_replace( '/', '\\/', $new ) : $new;
			},
			$html
		);
	}

	private function swap_domain( $s ) {
		$new = $this->opt['domain'];
		$cb  = function () use ( $new ) {
			return $new;
		};
		$cb_esc = function () use ( $new ) {
			return str_replace( '/', '\\/', $new );
		};
		$s = $this->rx( '#' . preg_quote( $this->home, '#' ) . '(?!/wp-(?:content|includes)/)#', $cb, $s );
		$e = str_replace( '/', '\\/', $this->home );
		return $this->rx( '#' . preg_quote( $e, '#' ) . '(?!\\\\/wp-(?:content|includes)\\\\/)#', $cb_esc, $s );
	}

	/* ------------------------------------------------------------------ *
	 * Internal page links
	 * ------------------------------------------------------------------ */

	private function page_link( $href ) {
		if ( '' === $href || preg_match( '~^(#|javascript:|mailto:|tel:|data:)~i', $href ) ) {
			return null;
		}
		$abs = $this->absolutize( $href, $this->page_url );
		if ( ! $abs ) {
			return null;
		}
		$frag = '';
		if ( false !== ( $p = strpos( $abs, '#' ) ) ) {
			$frag = substr( $abs, $p );
			$abs  = substr( $abs, 0, $p );
		}
		$target = $this->lookup( $abs );
		if ( null === $target ) {
			$this->note_unlinked( $abs );
			return null;
		}
		if ( $target === $this->cur_out ) {
			return '' !== $frag ? $frag : './';
		}
		$rel = $this->relative( $target, $this->cur_dir );
		if ( empty( $this->opt['index_html'] ) ) {
			$rel = preg_replace( '~(^|/)index\.html$~', '$1', $rel );
			if ( '' === $rel ) {
				$rel = './';
			}
		}
		return $this->encode_path( $rel ) . $frag;
	}

	private function encode_path( $path ) {
		$segs = explode( '/', $path );
		foreach ( $segs as &$s ) {
			if ( '' !== $s && '.' !== $s && '..' !== $s ) {
				$s = rawurlencode( $s );
			}
		}
		return implode( '/', $segs );
	}

	/* ------------------------------------------------------------------ *
	 * Forms & search injection
	 * ------------------------------------------------------------------ */

	private function inject_forms( $html ) {
		$cd   = $this->cur_dir;
		$lang = substr( (string) get_locale(), 0, 2 );

		return $this->rx(
			'#(<form\b[^>]*>)(.*?)(</form>)#is',
			function ( $m ) use ( $cd, $lang ) {
				$open  = $m[1];
				$inner = $m[2];

				// Search forms are handled client-side, not by the backend.
				if (
					preg_match( '#\smethod\s*=\s*["\']?get#i', $open ) ||
					preg_match( '#\srole\s*=\s*["\']?search#i', $open ) ||
					preg_match( '#<input\b[^>]*(?:name=["\']s["\']|type=["\']search["\'])#i', $inner )
				) {
					$this->flags['search'] = true;
					return $m[0];
				}
				// WooCommerce forms (add to cart, variations, checkout, login) are handled by pts-shop.js or left alone.
				if ( preg_match( '#\sclass\s*=\s*["\'][^"\']*(?:\bcart\b|variations_form|checkout|woocommerce-cart-form|woocommerce-form|woocommerce-ordering)#i', $open ) ) {
					return $m[0];
				}
				// Leave forms that post to another site or to wp-login/wp-admin.
				if ( preg_match( '#\saction\s*=\s*["\']([^"\']*)#i', $open, $a ) ) {
					$act = html_entity_decode( $a[1], ENT_QUOTES );
					if ( preg_match( '#wp-login\.php|wp-admin#i', $act ) ) {
						return $m[0];
					}
					$abs = $act ? $this->absolutize( $act, $this->page_url ) : null;
					if ( $abs && strtolower( (string) wp_parse_url( $abs, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( $this->home, PHP_URL_HOST ) ) ) {
						return $m[0];
					}
				}

				$open = preg_replace( '#\s(?:action|method|enctype)\s*=\s*(["\']).*?\1#is', '', $open ) ?? $open;
				$open = preg_replace( '#\s*>$#', '', $open ) . ' action="' . $this->relative( 'backend/form-handler.php', $cd ) . '" method="post" data-pts-form="1">';

				$hidden  = '<input type="hidden" name="_pts_page" value="' . esc_attr( $this->cur_out ) . '">';
				$hidden .= '<input type="hidden" name="_pts_lang" value="' . esc_attr( $lang ) . '">';
				$hidden .= '<input type="text" name="_pts_hp" value="" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0">';

				$this->flags['forms'] = true;
				$this->st['forms']    = (int) $this->st['forms'] + 1;
				return $open . $hidden . $inner . $m[3];
			},
			$html
		);
	}

	private function inject_scripts( $html ) {
		$tags = '';
		if ( $this->flags['forms'] ) {
			$tags .= '<script src="' . $this->relative( 'assets/js/pts-forms.js', $this->cur_dir ) . '"></script>' . "\n";
			$this->st['forms_js'] = true;
		}
		if ( $this->flags['search'] && ! empty( $this->opt['search'] ) ) {
			$tags .= '<script src="' . $this->relative( 'assets/js/pts-search.js', $this->cur_dir ) . '"></script>' . "\n";
			$this->st['search_js'] = true;
		}
		if ( ! empty( $this->opt['shop'] ) ) {
			$tags .= '<script src="' . $this->relative( 'assets/js/pts-shop.js', $this->cur_dir ) . '"></script>' . "\n";
			$this->st['shop_js'] = true;
		}
		if ( '' === $tags ) {
			return $html;
		}
		$pos = strripos( $html, '</body>' );
		return false !== $pos ? substr_replace( $html, $tags, $pos, 0 ) : $html . $tags;
	}

	/* ------------------------------------------------------------------ *
	 * CSS processing
	 * ------------------------------------------------------------------ */

	private function process_css( $css, $base_url, $from_dir ) {
		$re = '#@import\s+url\(\s*(["\']?)(.*?)\1\s*\)|@import\s+(["\'])(.*?)\3|url\(\s*(["\']?)(.*?)\5\s*\)#i';

		return $this->rx(
			$re,
			function ( $m ) use ( $base_url, $from_dir ) {
				if ( 0 === stripos( $m[0], '@import' ) ) {
					$u = '' !== $m[2] ? $m[2] : $m[4];
					return '@import url("' . $this->local( $u, 'css', $from_dir, $base_url ) . '")';
				}
				$u = trim( $m[6] );
				if ( '' === $u ) {
					return $m[0];
				}
				return 'url("' . $this->local( $u, null, $from_dir, $base_url ) . '")';
			},
			$css
		);
	}

	/* ------------------------------------------------------------------ *
	 * URL helpers & downloading
	 * ------------------------------------------------------------------ */

	private function local( $orig, $type, $from_dir, $base_url ) {
		$raw = html_entity_decode( trim( $orig ), ENT_QUOTES );
		if ( '' === $raw || preg_match( '~^(data:|#|javascript:|mailto:|tel:|about:|blob:)~i', $raw ) ) {
			return $orig;
		}
		$frag = '';
		if ( false !== ( $p = strpos( $raw, '#' ) ) ) {
			$frag = substr( $raw, $p );
			$raw  = substr( $raw, 0, $p );
		}
		$abs = $this->absolutize( $raw, $base_url );
		if ( ! $abs ) {
			return $orig;
		}
		$same = 0 === strcasecmp( (string) wp_parse_url( $abs, PHP_URL_HOST ), (string) wp_parse_url( $this->home, PHP_URL_HOST ) );
		if ( ! $same && empty( $this->opt['external'] ) ) {
			return $orig;
		}
		if ( ! isset( $this->map[ $abs ] ) ) {
			$this->plan_asset( $abs, $type, $same );
		}
		return $this->relative( $this->map[ $abs ], $from_dir ) . $frag;
	}

	private function absolutize( $url, $base ) {
		if ( preg_match( '~^https?://~i', $url ) ) {
			return $url;
		}
		if ( preg_match( '~^[a-z][a-z0-9+.-]*:~i', $url ) ) {
			return null;
		}
		$b = wp_parse_url( $base );
		if ( ! $b || empty( $b['host'] ) ) {
			return null;
		}
		$origin = $b['scheme'] . '://' . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		if ( 0 === strpos( $url, '//' ) ) {
			return $b['scheme'] . ':' . $url;
		}
		if ( '/' === $url[0] ) {
			return $origin . $this->norm( $url );
		}
		if ( '?' === $url[0] ) {
			return $origin . ( $b['path'] ?? '/' ) . $url;
		}
		$dir = isset( $b['path'] ) ? preg_replace( '~/[^/]*$~', '/', $b['path'] ) : '/';
		return $origin . $this->norm( $dir . $url );
	}

	private function norm( $path ) {
		$q = '';
		if ( false !== ( $p = strpos( $path, '?' ) ) ) {
			$q    = substr( $path, $p );
			$path = substr( $path, 0, $p );
		}
		$out = [];
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '..' === $seg ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
			} elseif ( '.' !== $seg ) {
				$out[] = $seg;
			}
		}
		return implode( '/', $out ) . $q;
	}

	private function relative( $to, $from_dir ) {
		if ( '' === $from_dir || '.' === $from_dir ) {
			return $to;
		}
		$f = explode( '/', trim( $from_dir, '/' ) );
		$t = explode( '/', $to );
		while ( $f && count( $t ) > 1 && $f[0] === $t[0] ) {
			array_shift( $f );
			array_shift( $t );
		}
		return str_repeat( '../', count( $f ) ) . implode( '/', $t );
	}

	private function type_by_ext( $ext ) {
		$types = [
			'css'   => [ 'css' ],
			'js'    => [ 'js', 'mjs' ],
			'img'   => [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp' ],
			'font'  => [ 'woff', 'woff2', 'ttf', 'otf', 'eot' ],
			'media' => [ 'mp4', 'webm', 'ogg', 'mp3', 'wav', 'm4a' ],
		];
		foreach ( $types as $t => $exts ) {
			if ( in_array( $ext, $exts, true ) ) {
				return $t;
			}
		}
		return 'other';
	}

	/** Decide the local path of an asset and queue its download (done later, in bounded steps). */
	private function plan_asset( $abs, $type, $same ) {
		$path = (string) wp_parse_url( $abs, PHP_URL_PATH );
		$name = sanitize_file_name( rawurldecode( basename( $path ) ) );
		if ( '' === $name ) {
			$name = 'file';
		}
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! $type ) {
			$type = $this->type_by_ext( $ext );
		}
		if ( 'css' === $type && 'css' !== $ext ) {
			$name .= '.css';
			$ext   = 'css';
		}
		if ( 'js' === $type && ! in_array( $ext, [ 'js', 'mjs' ], true ) ) {
			$name .= '.js';
			$ext   = 'js';
		}

		$folders = [ 'css' => 'css', 'js' => 'js', 'img' => 'img', 'font' => 'fonts', 'media' => 'media', 'other' => 'files' ];
		$folder  = $folders[ $type ] ?? 'files';
		$rel     = "assets/$folder/$name";
		if ( isset( $this->used[ $rel ] ) && $this->used[ $rel ] !== $abs ) {
			$rel = "assets/$folder/" . pathinfo( $name, PATHINFO_FILENAME ) . '-' . substr( md5( $abs ), 0, 6 ) . ( $ext ? ".$ext" : '' );
		}
		$this->used[ $rel ] = $abs;
		$this->map[ $abs ]  = $rel;
		$this->st['queue'][] = [ 'abs' => $abs, 'rel' => $rel, 'type' => $type, 'same' => (bool) $same ];
	}

	/** Download one queued asset. Returns '' on success or a short error message. */
	private function run_asset( $job ) {
		$abs  = $job['abs'];
		$rel  = $job['rel'];
		$type = $job['type'];
		$args = [
			'timeout'             => 20,
			'redirection'         => 5,
			'user-agent'          => self::UA,
			'sslverify'           => empty( $job['same'] ),
			'limit_response_size' => 52428800,
		];
		$res = ! empty( $job['same'] ) ? wp_remote_get( $abs, $args ) : wp_safe_remote_get( $abs, $args );
		if ( is_wp_error( $res ) ) {
			return $this->asset_fail( $rel, $abs, $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return $this->asset_fail( $rel, $abs, 'HTTP ' . $code );
		}
		$body = wp_remote_retrieve_body( $res );

		if ( 'css' === $type ) {
			$body = preg_replace( '~/\*[#@]\s*sourceMappingURL=.*?\*/~', '', $body ) ?? $body;
			$body = $this->min_css( $this->process_css( $body, $abs, dirname( $rel ) ) );
		} elseif ( 'js' === $type ) {
			$body = preg_replace( '~^\s*//[#@]\s*sourceMappingURL=.*$~m', '', $body ) ?? $body;
		}

		$full = $this->out . '/' . $rel;
		wp_mkdir_p( dirname( $full ) );
		file_put_contents( $full, $body );
		return '';
	}

	private function asset_fail( $rel, $abs, $why ) {
		$this->st['failed'][ $rel ] = $abs;
		$this->log[]                = 'FAILED ' . $abs . ' — ' . $why;
		return $abs . ' — ' . $why;
	}

	/* ================================================================== *
	 * Finishing: backend, search index, sitemap, README, ZIP
	 * ================================================================== */

	private function tpl( $name ) {
		return (string) file_get_contents( PTS_DIR . 'templates/' . $name );
	}

	private function put( $rel, $content ) {
		$full = $this->out . '/' . $rel;
		wp_mkdir_p( dirname( $full ) );
		file_put_contents( $full, $content );
	}

	private function write_extras() {
		$notes = [];
		$shop  = ! empty( $this->opt['shop'] ) && ! empty( $this->st['shop_js'] ) && ! empty( $this->st['catalog'] );
		$need  = ! empty( $this->st['forms'] ) || $shop;

		if ( $need ) {
			$deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			$cfg  = [
				'to'          => (string) $this->opt['email'],
				'from'        => '',
				'store'       => true,
				'data_file'   => 'submissions-' . wp_generate_password( 24, false, false ) . '.jsonl',
				'rate_limit'  => 5,
				'rate_window' => 600,
				'lang'        => substr( (string) get_locale(), 0, 2 ),
			];
			$this->admin_pass  = wp_generate_password( 12, false, false );
			$cfg['admin_hash'] = password_hash( $this->admin_pass, PASSWORD_DEFAULT );
			if ( $shop ) {
				$cfg['orders_file']       = 'orders-' . wp_generate_password( 24, false, false ) . '.jsonl';
				$cfg['currency']          = (string) get_woocommerce_currency();
				$cfg['shipping_flat']     = (float) ( $this->opt['ship_flat'] ?? 0 );
				$cfg['free_over']         = (float) ( $this->opt['ship_free'] ?? 0 );
				$cfg['cod']               = true;
				$cfg['zarinpal_merchant'] = (string) ( $this->opt['merchant'] ?? '' );
				$cfg['customer_mail']     = true;
				$cfg['lang']              = substr( (string) get_locale(), 0, 2 );
			}
			$this->put( 'backend/config.php', "<?php\n// Generated by Page to Static. Edit these values as needed.\nreturn " . var_export( $cfg, true ) . ";\n" );
			$this->put( 'backend/.htaccess', '<FilesMatch "^(config|lib)\.php$">' . "\n" . $deny . "</FilesMatch>\n" );
			$this->put( 'backend/data/.htaccess', $deny );
			$this->put( 'backend/data/index.html', '' );
			$this->put( 'backend/lib.php', $this->tpl( 'lib.php.tpl' ) );
			$this->put( 'backend/admin.php', $this->tpl( 'admin.php.tpl' ) );
			$notes[] = 'admin';
		}

		// Form backend.
		if ( ! empty( $this->st['forms'] ) ) {
			$this->put( 'backend/form-handler.php', $this->tpl( 'form-handler.php.tpl' ) );
			$this->put( 'assets/js/pts-forms.js', $this->tpl( 'pts-forms.js' ) );
			$notes[] = 'forms';
		}

		// Shop (WooCommerce).
		if ( $shop ) {
			$this->write_shop();
			$notes[] = 'shop';
		}

		// Client-side search.
		if ( ! empty( $this->st['search_js'] ) && ! empty( $this->st['search'] ) ) {
			$this->put( 'search-index.json', wp_json_encode( $this->st['search'], JSON_UNESCAPED_UNICODE ) );
			$this->put( 'assets/js/pts-search.js', $this->tpl( 'pts-search.js' ) );
			$notes[] = 'search';
		}

		// Sitemap & robots (only when the final domain is known).
		if ( $this->opt['domain'] ) {
			$urls = '';
			foreach ( $this->st['pages'] as $p ) {
				$path  = preg_replace( '~(^|/)index\.html$~', '$1', $p['out'] );
				$urls .= '  <url><loc>' . esc_url( $this->opt['domain'] . '/' . $this->encode_path( $path ) ) . "</loc></url>\n";
			}
			$this->put( 'sitemap.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n" . $urls . "</urlset>\n" );
			$this->put( 'robots.txt', "User-agent: *\nAllow: /\nDisallow: /backend/\nSitemap: " . $this->opt['domain'] . "/sitemap.xml\n" );
		}

		if ( ! empty( $this->opt['deploy'] ) ) {
			$this->put( '.htaccess', $this->htaccess() );
			$this->put( '_headers', "/assets/*\n  Cache-Control: public, max-age=2592000\n/*\n  X-Content-Type-Options: nosniff\n  Referrer-Policy: strict-origin-when-cross-origin\n" );
			$this->put( '.nojekyll', '' );
			$notes[] = 'deploy';
		}

		$this->put( 'README.txt', $this->readme( $notes ) );

		$report = [
			'Pages exported: ' . (int) $this->st['done'],
			'Assets saved: ' . count( $this->map ),
			'Forms converted: ' . (int) $this->st['forms'],
			'Products in catalog: ' . (int) ( $this->st['products'] ?? 0 ),
			'Search entries: ' . count( $this->st['search'] ),
			'Minify saved bytes: ' . (int) ( $this->st['saved'] ?? 0 ),
			'',
		];
		$report = array_merge( $report, $this->log ? $this->log : [ 'No errors.' ] );
		if ( ! empty( $this->st['unlinked'] ) ) {
			$report[] = '';
			$report[] = 'Internal links to pages that were NOT exported (they still point to the original site):';
			foreach ( $this->st['unlinked'] as $u => $i ) {
				$report[] = '  ' . $u . '  (' . (int) $i['n'] . ' links, first on ' . $i['from'] . ')';
			}
		}
		$this->put( 'export-report.txt', implode( "\n", $report ) );
	}

	private function product_href( $url ) {
		$out = $this->lookup( $url );
		if ( null === $out ) {
			return $url;
		}
		$href = $out;
		if ( empty( $this->opt['index_html'] ) ) {
			$href = preg_replace( '~(^|/)index\.html$~', '$1', $href );
		}
		return $this->encode_path( $href );
	}

	private function plan_shop() {
		$dec    = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 0;
		$cur    = (string) get_woocommerce_currency();
		$labels = [ 'IRT' => 'تومان', 'IRR' => 'ریال', 'IRHT' => 'هزار تومان', 'IRHR' => 'هزار ریال' ];
		$label  = $labels[ $cur ] ?? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
		$merch  = (string) ( $this->opt['merchant'] ?? '' );

		$methods = [ 'cod' ];
		if ( '' !== $merch && in_array( $cur, [ 'IRT', 'IRR' ], true ) ) {
			$methods[] = 'zarinpal';
		}

		$display = function ( $p, $price = null ) {
			if ( function_exists( 'wc_get_price_to_display' ) ) {
				return (float) ( null === $price ? wc_get_price_to_display( $p ) : wc_get_price_to_display( $p, [ 'price' => $price ] ) );
			}
			return (float) ( null === $price ? $p->get_price() : $price );
		};

		$products = [];
		$list     = wc_get_products( [ 'status' => 'publish', 'limit' => 2000, 'type' => [ 'simple', 'variable' ] ] );
		foreach ( (array) $list as $p ) {
			$id = $p->get_id();
			$e  = [
				'n' => $p->get_name(),
				'p' => $display( $p ),
				's' => $p->is_in_stock() ? 1 : 0,
				't' => $p->get_type(),
				'u' => $this->product_href( get_permalink( $id ) ),
			];
			$img = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
			if ( $img ) {
				$e['i'] = $this->local( $img, 'img', '', home_url( '/' ) );
			}
			if ( 'variable' === $p->get_type() ) {
				$e['v'] = [];
				foreach ( (array) $p->get_available_variations() as $v ) {
					$e['v'][ (string) $v['variation_id'] ] = [
						'p' => (float) $v['display_price'],
						's' => ! empty( $v['is_in_stock'] ) ? 1 : 0,
						'a' => (object) ( isset( $v['attributes'] ) ? $v['attributes'] : [] ),
					];
				}
				$e['p'] = $display( $p, (float) $p->get_variation_price( 'min' ) );
			}
			$products[ (string) $id ] = $e;
		}
		$this->st['products']     = count( $products );
		$this->st['shop_planned'] = true;

		$href = function ( $page_id ) {
			return $page_id > 0 ? $this->product_href( get_permalink( $page_id ) ) : '';
		};
		$catalog = [
			'meta'     => [
				'cur'           => $cur,
				'label'         => $label,
				'decimals'      => $dec,
				'cart'          => $href( (int) wc_get_page_id( 'cart' ) ),
				'checkout'      => $href( (int) wc_get_page_id( 'checkout' ) ),
				'shipping_flat' => (float) ( $this->opt['ship_flat'] ?? 0 ),
				'free_over'     => (float) ( $this->opt['ship_free'] ?? 0 ),
				'methods'       => $methods,
				'lang'          => substr( (string) get_locale(), 0, 2 ),
			],
			'products' => (object) $products,
		];
		$this->st['catalog'] = $catalog;
	}

	private function write_shop() {
		$this->put( 'catalog.json', wp_json_encode( $this->st['catalog'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		$this->put( 'backend/order.php', $this->tpl( 'order.php.tpl' ) );
		$this->put( 'backend/payment-callback.php', $this->tpl( 'payment-callback.php.tpl' ) );
		$this->put( 'assets/js/pts-shop.js', $this->tpl( 'pts-shop.js' ) );
	}

	private function readme( array $notes ) {
		$t  = "راهنمای استقرار سایت استاتیک\n==============================\n\n";
		$t .= "۱) همه‌ی فایل‌های این ZIP را در ریشه‌ی هاست (public_html) آپلود کنید.\n";
		$t .= "۲) فایل index.html صفحه‌ی اصلی است. هر صفحه در پوشه‌ی خودش با نام index.html قرار دارد.\n";
		if ( in_array( 'forms', $notes, true ) || in_array( 'shop', $notes, true ) ) {
			$t .= "\nبک‌اند (پوشه‌ی backend)\n------------------------\n";
			$t .= "- هاست باید PHP 7.4 یا بالاتر داشته باشد و تابع mail() فعال باشد.\n";
			$t .= "- ایمیل گیرنده و تنظیمات محدودیت ارسال در backend/config.php است.\n";
			$t .= "- داده‌ها در backend/data/ ذخیره می‌شوند (نام فایل‌ها تصادفی است). اگر وب‌سرور شما Nginx است، دسترسی مستقیم به backend/data/ و فایل‌های config.php و lib.php را در تنظیمات سرور ببندید (فایل‌های .htaccess فقط روی Apache اثر دارند).\n";
			$t .= "- ایمیل‌های ارسالی از هاست‌های اشتراکی گاهی در اسپم می‌افتند؛ بعد از استقرار یک تست بفرستید.\n";
		}
		if ( in_array( 'forms', $notes, true ) ) {
			$t .= "- فایل‌های پیوست فرم‌ها دریافت نمی‌شوند.\n";
		}
		if ( in_array( 'shop', $notes, true ) ) {
			$t .= "\nفروشگاه\n--------\n";
			$t .= "- سبد خرید در مرورگر مشتری (localStorage) نگه داشته می‌شود و سفارش از صفحه‌ی تسویه‌حساب به backend/order.php ارسال می‌شود.\n";
			$t .= "- قیمت‌ها و موجودی از فایل catalog.json خوانده می‌شود و مبلغ نهایی سمت سرور دوباره محاسبه می‌شود (قیمت ارسال‌شده از مرورگر معتبر نیست). برای تغییر قیمت یا موجودی، catalog.json را ویرایش یا دوباره خروجی بگیرید.\n";
			$t .= "- سفارش‌ها به ایمیل می‌آیند و در backend/data/orders-*.jsonl هم ذخیره می‌شوند.\n";
			$t .= "- پرداخت آنلاین فقط با زرین‌پال و فقط وقتی مرچنت‌کد وارد شده باشد و واحد پول سایت تومان یا ریال باشد فعال است. قبل از راه‌اندازی عمومی حتماً با یک مبلغ کم آزمایش کنید.\n";
			$t .= "- مالیات، روش‌های ارسال پیچیده، کد تخفیف، حساب کاربری و محصولات گروهی/خارجی پشتیبانی نمی‌شوند. هزینه‌ی ارسال ثابت در backend/config.php قابل تغییر است.\n";
		}
		if ( in_array( 'admin', $notes, true ) ) {
			$t .= "\nپنل مدیریت\n-----------\n";
			$t .= "- آدرس: /backend/admin.php (دیدن سفارش‌ها و پیام‌ها و تغییر وضعیت سفارش). رمز ورود فقط یک‌بار در پایان تبدیل داخل داشبورد افزونه نمایش داده می‌شود و در این ZIP ذخیره نشده است.\n";
			$t .= "- برای تغییر رمز، با password_hash یک هش جدید بسازید و مقدار admin_hash را در backend/config.php عوض کنید.\n";
			$t .= "- حتماً از HTTPS استفاده کنید.\n";
		}
		if ( in_array( 'deploy', $notes, true ) ) {
			$t .= "\nانتشار\n------\n";
			$t .= "- 404.html صفحه‌ی خطای هم‌قالب سایت است؛ در Apache با .htaccess و در Netlify/Cloudflare Pages خودکار استفاده می‌شود.\n";
			$t .= "- .htaccess (فقط Apache): فشرده‌سازی، کش مرورگر و هدرهای امنیتی. _headers برای Netlify و Cloudflare Pages است.\n";
			$t .= "- اگر سایت در یک زیرپوشه منتشر می‌شود، آدرس‌های 404.html را متناسب با آن تنظیم کنید.\n";
		}
		if ( in_array( 'search', $notes, true ) ) {
			$t .= "\nجستجو\n------\nجستجو داخل مرورگر با فایل search-index.json انجام می‌شود و به سرور نیاز ندارد.\n";
		}
		$t .= "\nچیزهایی که خودکار کار نمی‌کنند: ورود کاربران و درخواست‌های AJAX افزونه‌های وردپرس. فایل export-report.txt را برای خطاها ببینید.\n";
		return $t;
	}

	private function zip_site() {
		$zip_path = $this->job_dir . '/export.zip';
		$zip      = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'zip', 'ساخت فایل ZIP ممکن نشد.' );
		}
		$base = str_replace( '\\', '/', $this->out );
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->out, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file->isFile() ) {
				$full = str_replace( '\\', '/', $file->getPathname() );
				$zip->addFile( $full, ltrim( substr( $full, strlen( $base ) ), '/' ) );
			}
		}
		$zip->close();
		return $zip_path;
	}

	private function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : wp_delete_file( $f->getPathname() );
		}
		rmdir( $dir );
	}
}

PTS_Plugin::init();
