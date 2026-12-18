<?php
/**
 * Edit term, global transformations template.
 *
 * @package Cloudinary
 */

use Cloudinary\Utils;

$taxonomy_slug = Utils::get_sanitized_text( 'taxonomy' );
$tax_object    = get_taxonomy( $taxonomy_slug );

// We should be in the context of a term edit screen.
if ( ! $tax_object instanceof WP_Taxonomy ) {
	return;
}

$label = $tax_object->labels->singular_name;
?>
<?php foreach ( $this->taxonomy_fields as $context => $set ) : ?>
	<?php
	$collapse_id = 'cld-collapse-' . sanitize_html_class( $context );
	$heading     = sprintf(
		// translators: The taxonomy label and the context.
		__( 'Cloudinary %1$s %2$s Transformations', 'cloudinary' ),
		$label,
		ucwords( $context )
	);
	// translators: The transformation context (e.g. Image, Video).
	$toggle_label = sprintf( __( 'Toggle %s transformations', 'cloudinary' ), ucwords( $context ) );
	?>
	<tbody class="cloudinary-term-transformations">
		<tr>
			<td colspan="2">
				<div class="cloudinary-collapsible__toggle" data-collapsible-target="<?php echo esc_attr( $collapse_id ); ?>">
					<h3><?php echo esc_html( $heading ); ?></h3>
					<button
						type="button"
						aria-expanded="false"
						aria-controls="<?php echo esc_attr( $collapse_id ); ?>"
						aria-label="<?php echo esc_attr( $toggle_label ); ?>"
					><i class="dashicons dashicons-arrow-down-alt2"></i></button>
				</div>
			</td>
		</tr>
	</tbody>
	<tbody id="<?php echo esc_attr( $collapse_id ); ?>" hidden class="cloudinary-term-transformations">
		<?php if ( ! empty( $lock ) ) : ?>
			<?php // Show the values without fields, so nothing is submitted. ?>
			<tr class="form-field">
				<td colspan="2">
					<p class="description cloudinary-term-transformations-locked"><?php echo $this->get_lock_notice( $lock ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				</td>
			</tr>
			<?php foreach ( $set as $setting ) : ?>
				<?php
				if ( 'text' !== $setting->get_param( 'type' ) ) {
					continue;
				}
				$value = $setting->get_value();
				?>
				<tr class="form-field term-<?php echo esc_attr( $setting->get_slug() ); ?>-wrap">
					<th scope="row"><?php echo esc_html( $setting->get_param( 'title' ) ); ?></th>
					<td>
						<?php if ( '' !== (string) $value ) : ?>
							<code><?php echo esc_html( $value ); ?></code>
						<?php else : ?>
							<?php esc_html_e( 'None', 'cloudinary' ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		<?php else : ?>
			<?php foreach ( $set as $setting ) : ?>
				<tr class="form-field term-<?php echo esc_attr( $setting->get_slug() ); ?>-wrap">
					<th scope="row">
						<label for="cloudinary_<?php echo esc_attr( $setting->get_slug() ); ?>"><?php echo esc_html( $setting->get_param( 'title' ) ); ?></label>
					</th>
					<td>
						<?php $setting->set_param( 'title', null ); ?>
						<?php $setting->set_param( 'tooltip_text', null ); ?>
						<?php $setting->get_component()->render( true ); ?>
					</td>
				</tr>
			<?php endforeach; ?>
		<?php endif; ?>
	</tbody>
<?php endforeach; ?>
