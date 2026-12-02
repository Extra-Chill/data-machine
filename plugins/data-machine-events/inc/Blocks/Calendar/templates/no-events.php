<?php
/**
 * No Events Template
 *
 * Renders the empty state message when no events are found.
 *
 * @var string $search_prelude Optional search prelude HTML (kses-sanitized on output).
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<div class="data-machine-events-no-events">
	<p><?php esc_html_e( 'No events found.', 'data-machine-events' ); ?></p>
	<?php if ( ! empty( $search_prelude ) ) : ?>
		<div class="data-machine-events-search-prelude"><?php echo wp_kses_post( $search_prelude ); ?></div>
	<?php endif; ?>
	<p>
		<button type="button" class="data-machine-events-no-events-today-link">
			<?php esc_html_e( 'Show events from Today', 'data-machine-events' ); ?>
		</button>
	</p>
</div>