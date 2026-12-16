<?php
/** 共通フッター */
if ( ! defined( 'ABSPATH' ) ) exit;
$d   = tsunagu_defaults();
$top = tsunagu_top_page_id(); // フッターの項目も、どのページでもTOPページの設定を使う
?>
<footer class="site-footer">
	<?php get_template_part( 'template-parts/footer', 'pickup' ); ?>
	<div class="container site-footer__bottom">
		<?php $mail = tsunagu_field( 'hero_contact_email', $d['hero_contact_email'], $top ); ?>
		<?php if ( $mail ) : ?>
		<p class="site-footer__contact">
			<span><?php echo esc_html( tsunagu_field( 'hero_contact_label', $d['hero_contact_label'], $top ) ); ?></span>
			<a href="mailto:<?php echo esc_attr( $mail ); ?>"><?php echo esc_html( $mail ); ?></a>
		</p>
		<?php endif; ?>
		<small class="site-footer__copy"><?php echo esc_html( tsunagu_field( 'footer_copyright', $d['footer_copyright'], $top ) ); ?></small>
	</div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
