<?php
/**
 * Automations admin page: everything Data Machine does by itself, in one list.
 *
 * An automation is a flow with its pipeline, described by what it does. The Pipelines page edits its
 * steps.
 *
 * @package DataMachine\Core\Admin\Pages\Automations
 */

namespace DataMachine\Core\Admin\Pages\Automations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function datamachine_register_automations_admin_page_filters() {
	add_filter(
		'datamachine_admin_pages',
		function ( $pages ) {
			$pages['automations'] = array(
				'page_title' => __( 'Automations', 'data-machine' ),
				'menu_title' => __( 'Automations', 'data-machine' ),
				'capability' => 'datamachine_manage_flows',
				'position'   => 1,
				'templates'  => __DIR__ . '/templates/',
				'assets'     => array(
					'css' => array(
						'wp-components'                 => array( 'file' => null ),
						'datamachine-shared-pagination' => array( 'file' => 'inc/Core/Admin/shared/styles/pagination.css' ),
						'datamachine-automations-page'  => array(
							'file' => 'inc/Core/Admin/Pages/Automations/assets/css/automations-page.css',
							'deps' => array( 'datamachine-shared-pagination' ),
						),
					),
					'js'  => array(
						'datamachine-automations-react' => array(
							'file'     => 'inc/Core/Admin/assets/build/automations-react.js',
							'deps'     => array( 'wp-element', 'wp-components', 'wp-i18n', 'wp-api-fetch', 'wp-dom-ready', 'wp-url' ),
							'localize' => array(
								'object' => 'dataMachineConfig',
								'data'   => array(
									'restNamespace' => 'datamachine/v1',
									'restNonce'     => wp_create_nonce( 'wp_rest' ),
									'locale'        => str_replace( '_', '-', get_user_locale() ),
									'pipelinesUrl'  => admin_url( 'admin.php?page=datamachine-pipelines' ),
								),
							),
						),
					),
				),
			);
			return $pages;
		}
	);
}

add_action( 'init', __NAMESPACE__ . '\\datamachine_register_automations_admin_page_filters' );
