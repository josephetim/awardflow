<?php
/**
 * Post type, status and meta registration.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\PostTypes;

use AwardFlow\Capabilities;

/**
 * Registers categories, entries, entry statuses and category meta.
 */
final class Registrar {

	/**
	 * Registers everything. Hooked to `init`.
	 */
	public function register(): void {
		$this->register_category();
		$this->register_entry();
		$this->register_statuses();
		$this->register_category_meta();
	}

	/**
	 * Award categories, managed in the admin by awards managers.
	 */
	private function register_category(): void {
		register_post_type(
			PostType::Category->value,
			array(
				'labels'          => array(
					'name'               => __( 'Award categories', 'awardflow' ),
					'singular_name'      => __( 'Award category', 'awardflow' ),
					'menu_name'          => __( 'Awards', 'awardflow' ),
					'all_items'          => __( 'Categories', 'awardflow' ),
					'add_new_item'       => __( 'Add award category', 'awardflow' ),
					'edit_item'          => __( 'Edit award category', 'awardflow' ),
					'new_item'           => __( 'New award category', 'awardflow' ),
					'search_items'       => __( 'Search award categories', 'awardflow' ),
					'not_found'          => __( 'No award categories found.', 'awardflow' ),
					'not_found_in_trash' => __( 'No award categories found in Trash.', 'awardflow' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'show_in_rest'    => false,
				'menu_icon'       => 'dashicons-awards',
				'supports'        => array( 'title', 'editor' ),
				'rewrite'         => false,
				'query_var'       => false,
				'map_meta_cap'    => true,
				'capability_type' => 'post',
				'capabilities'    => self::capabilities( Capabilities::MANAGE_AWARDS, Capabilities::MANAGE_AWARDS, Capabilities::MANAGE_AWARDS ),
			)
		);
	}

	/**
	 * Nominations. Never public, and only created through the nomination service.
	 */
	private function register_entry(): void {
		register_post_type(
			PostType::Entry->value,
			array(
				'labels'              => array(
					'name'          => __( 'Entries', 'awardflow' ),
					'singular_name' => __( 'Entry', 'awardflow' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'supports'            => array( 'editor' ),
				'rewrite'             => false,
				'query_var'           => false,
				'map_meta_cap'        => true,
				'capability_type'     => 'post',
				'capabilities'        => self::capabilities( Capabilities::REVIEW_ENTRIES, 'do_not_allow', Capabilities::MANAGE_AWARDS ),
			)
		);
	}

	/**
	 * The stages of an entry. See EntryStatus for the 20-character limit.
	 */
	private function register_statuses(): void {
		$statuses = array(
			EntryStatus::Submitted->value  => array(
				_x( 'Submitted', 'entry status', 'awardflow' ),
				/* translators: %s: number of entries. */
				_n_noop( 'Submitted <span class="count">(%s)</span>', 'Submitted <span class="count">(%s)</span>', 'awardflow' ),
			),
			EntryStatus::Eligible->value   => array(
				_x( 'Eligible', 'entry status', 'awardflow' ),
				/* translators: %s: number of entries. */
				_n_noop( 'Eligible <span class="count">(%s)</span>', 'Eligible <span class="count">(%s)</span>', 'awardflow' ),
			),
			EntryStatus::Ineligible->value => array(
				_x( 'Ineligible', 'entry status', 'awardflow' ),
				/* translators: %s: number of entries. */
				_n_noop( 'Ineligible <span class="count">(%s)</span>', 'Ineligible <span class="count">(%s)</span>', 'awardflow' ),
			),
			EntryStatus::Shortlist->value  => array(
				_x( 'Shortlisted', 'entry status', 'awardflow' ),
				/* translators: %s: number of entries. */
				_n_noop( 'Shortlisted <span class="count">(%s)</span>', 'Shortlisted <span class="count">(%s)</span>', 'awardflow' ),
			),
			EntryStatus::Winner->value     => array(
				_x( 'Winner', 'entry status', 'awardflow' ),
				/* translators: %s: number of entries. */
				_n_noop( 'Winner <span class="count">(%s)</span>', 'Winners <span class="count">(%s)</span>', 'awardflow' ),
			),
			EntryStatus::Withdrawn->value  => array(
				_x( 'Withdrawn', 'entry status', 'awardflow' ),
				/* translators: %s: number of entries. */
				_n_noop( 'Withdrawn <span class="count">(%s)</span>', 'Withdrawn <span class="count">(%s)</span>', 'awardflow' ),
			),
		);

		foreach ( $statuses as $name => [ $label, $label_count ] ) {
			register_post_status(
				$name,
				array(
					'label'                     => $label,
					'label_count'               => $label_count,
					'public'                    => false,
					'protected'                 => true,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
				)
			);
		}
	}

	/**
	 * Category settings, with types and defaults.
	 */
	public function register_category_meta(): void {
		foreach ( CategoryMeta::definitions() as $key => $definition ) {
			register_post_meta(
				PostType::Category->value,
				$key,
				array(
					'type'          => $definition['type'],
					'default'       => $definition['default'],
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => static fn ( $allowed, $meta_key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id ),
				)
			);
		}
	}

	/**
	 * Maps every post capability of a type to plugin capabilities.
	 *
	 * With map_meta_cap on, WordPress turns checks such as `edit_post` for one
	 * post into these primitive capabilities.
	 *
	 * @param string $edit   Capability to view and edit.
	 * @param string $create Capability to create.
	 * @param string $delete Capability to delete.
	 * @return array<string, string>
	 */
	private static function capabilities( string $edit, string $create, string $delete ): array {
		return array(
			'edit_posts'             => $edit,
			'edit_others_posts'      => $edit,
			'edit_private_posts'     => $edit,
			'edit_published_posts'   => $edit,
			'publish_posts'          => $edit,
			'read_private_posts'     => $edit,
			'create_posts'           => $create,
			'delete_posts'           => $delete,
			'delete_private_posts'   => $delete,
			'delete_published_posts' => $delete,
			'delete_others_posts'    => $delete,
		);
	}
}
