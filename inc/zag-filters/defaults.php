<?php
/**
 * Default values for Zag filters: a filter that starts pre-selected.
 *
 * Bricks has no notion of a filter default. A filter is applied on page load
 * only when its URL parameter is present, so that is the channel used here:
 * on a page load (never on a filter request) each Zag filter with a Default
 * value and no parameter of its own gets one written into $_GET before Bricks
 * reads it. Everything downstream then behaves exactly as if the visitor had
 * arrived on `?param=value`: the query is filtered server-side, the element
 * renders with the value selected, counts and chips agree.
 *
 * Filter requests are left alone on purpose. There the visitor's own state is
 * in selectedFilters, and a filter missing from it means "cleared". The
 * frontend keeps a default from ever being lost on the way: it is the Bricks
 * filter's originalValue, so Reset returns to it, and with "Require a
 * selection" an empty value is swapped back for it (src/zag-filters/bricks.js).
 *
 * See docs/zag-filters/defaults.md.
 */

namespace Zag;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The element's default as a list of option values.
 *
 * Stored as one comma-separated text setting, so a multi-select can start
 * with several. A single value element keeps the first.
 *
 * @param array $settings Element settings.
 * @param bool  $multiple Whether the element holds several values.
 * @return string[]
 */
function default_values( $settings, $multiple ) {
	$raw = (string) ( $settings['zagDefault'] ?? '' );

	$values = array_values(
		array_filter(
			array_map( 'trim', explode( ',', $raw ) ),
			static function ( $value ) {
				return $value !== '';
			}
		)
	);

	return $multiple ? $values : array_slice( $values, 0, 1 );
}

/** Whether the element may never be left empty. Meaningless without a default. */
function requires_value( $settings, $multiple ) {
	return ! empty( $settings['zagRequireValue'] ) && default_values( $settings, $multiple ) !== [];
}

/**
 * The query string key Bricks reads a filter's value from: its URL parameter
 * (nice name) setting, or `brx_<element id>` when that is blank.
 */
function filter_url_key( $element_id, $settings ) {
	$nice_name = (string) ( $settings['filterNiceName'] ?? '' );

	return $nice_name !== '' ? $nice_name : 'brx_' . $element_id;
}

/**
 * What to add to the query string so every defaulted filter applies.
 *
 * Pure, so the tests can drive it: give it page elements and the current
 * query string, get back only the keys that are missing. A filter the URL
 * already sets (to anything, empty included) is the visitor's choice and wins.
 *
 * @param array $elements Bricks elements (flat list, as stored).
 * @param array $query    The current query string ($_GET).
 * @return array Key => value (string, or string[] for a multi-select).
 */
function default_query_params( $elements, $query ) {
	$params = [];

	foreach ( (array) $elements as $element ) {
		$name = $element['name'] ?? '';

		if ( ! array_key_exists( $name, element_map() ) || empty( $element['id'] ) ) {
			continue;
		}

		$settings = element_settings( $name, $element['settings'] ?? [] );
		$multiple = $name !== 'zag-sort' && ! empty( $settings['zagMultiple'] );
		$values   = default_values( $settings, $multiple );
		$key      = filter_url_key( $element['id'], $settings );

		if ( $values === [] || array_key_exists( $key, $query ) || array_key_exists( $key, $params ) ) {
			continue;
		}

		$params[ $key ] = $multiple ? $values : $values[0];
	}

	return $params;
}

/**
 * Builder controls: Default value, and Require a selection.
 *
 * @param string $description What a value looks like for this element.
 * @param bool   $with_required Offer "Require a selection" too.
 */
function default_value_controls( $description, $with_required = true ) {
	$controls = [];

	$controls['zagDefault'] = [
		'type'           => 'text',
		'label'          => esc_html__( 'Default value', 'zag' ),
		'inline'         => true,
		'hasDynamicData' => false,
		'description'    => $description,
	];

	// Phrased as the exception, like every other Zag checkbox. See README "Conventions".
	if ( $with_required ) {
		$controls['zagRequireValue'] = [
			'type'        => 'checkbox',
			'label'       => esc_html__( 'Require a selection', 'zag' ),
			'description' => esc_html__( 'Never leave the filter empty: clearing it, or removing its chip, puts the default back.', 'zag' ),
			'required'    => [ 'zagDefault', '!=', '' ],
		];
	}

	return $controls;
}

/**
 * Writes the defaults into $_GET on page loads.
 *
 * Runs at the earliest of three moments, and only once it has page data to
 * read: template_redirect (before anything renders), the first posts query
 * Bricks builds (a loop above every filter), and each Zag filter's own
 * settings (one the page scan could not see, such as inside a component).
 */
class Filter_Defaults {
	private $scanned = false;

	public function __construct() {
		add_action( 'template_redirect', [ $this, 'apply_page_defaults' ], 0 );

		add_filter(
			'bricks/posts/query_vars',
			function ( $query_vars ) {
				$this->apply_page_defaults();

				return $query_vars;
			},
			1
		);

		add_filter( 'bricks/element/settings', [ $this, 'apply_element_default' ], 1, 2 );
	}

	/** A page load on the frontend: not a filter request, the builder or admin. */
	private function is_page_load() {
		if ( is_admin() || wp_doing_ajax() || Query_Filters_Bridge::is_filter_request() ) {
			return false;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}

		return ! ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() );
	}

	public function apply_page_defaults() {
		if ( $this->scanned || ! $this->is_page_load() ) {
			return;
		}

		$elements = Query_Filters_Bridge::active_template_elements();

		// Templates not resolved yet: try again at the next moment.
		if ( $elements === null ) {
			return;
		}

		$this->scanned = true;
		$this->merge( default_query_params( $elements, $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function apply_element_default( $settings, $element ) {
		if ( ! is_object( $element ) || ! array_key_exists( $element->name ?? '', element_map() ) || ! $this->is_page_load() ) {
			return $settings;
		}

		$this->apply_page_defaults();

		$this->merge(
			default_query_params(
				[
					[
						'id'       => $element->id,
						'name'     => $element->name,
						'settings' => $settings,
					],
				],
				$_GET // phpcs:ignore WordPress.Security.NonceVerification
			)
		);

		return $settings;
	}

	private function merge( $params ) {
		foreach ( $params as $key => $value ) {
			$_GET[ $key ]     = $value;
			$_REQUEST[ $key ] = $value;
		}
	}
}
