<?php defined( 'ABSPATH' ) || exit; ?>
	</main>
	<?php echo phloop_part( 'ticker.html' ); // phpcs:ignore -- snapshot markup ?>
	<?php echo phloop_part( 'footer.html' ); // phpcs:ignore ?>
	<?php phloop_sticky_bar(); ?>
	<?php echo phloop_part( 'cart-drawer.html' ); // phpcs:ignore ?>
	<script>window.PHLOOP_MRP = <?php echo wp_json_encode( (object) phloop_mrp_map() ); ?>;</script>
	<?php wp_footer(); ?>
</body>
</html>
