<?php
/**
 * MM_Mod_Schema — JSON-LD @graph builder.
 *
 * Emits a single <script type="application/ld+json"> block per page.
 * Nodes are added by this module and by MM_Mod_Local and MM_Mod_Author.
 * All nodes share a consistent @id convention: {site_url}#{fragment}.
 */

defined( 'ABSPATH' ) || exit;

class MM_Mod_Schema extends MM_Mod_Base {

	/**
	 * Schema types outside the CreativeWork family (verified against the
	 * schema.org validator: Place/Intangible lineages reject headline,
	 * datePublished, dateModified, isPartOf, breadcrumb, primaryImageOfPage).
	 * These render as content nodes with the Thing-level base (name +
	 * mainEntityOfPage) while the WebPage node carries the page fields.
	 */
	private const NON_CREATIVEWORK_TYPES = [
		'TouristDestination',
		'Place',
		'Event',
		'Service',
		'TouristTrip',
		'Vehicle',
		'Product',
		'LocalBusiness',
		'Organization',
	];

	public function populate( array &$data, MM_Page_Context $context, MM_Site_Settings $settings ): void {
		// Media schema: scan content for actual media on singular pages.
		if ( $context->is_singular() ) {
			$this->add_media_schema( $data, $context );
		}

		// WebSite node (emitted on every page, referenced by other nodes).
		$this->add_website_node( $data, $settings );

		// WebPage / subtype node.
		$this->add_webpage_node( $data, $context, $settings );

		// BreadcrumbList.
		if ( $settings->get( 'schema.breadcrumbs', true ) ) {
			$this->add_breadcrumb_node( $data, $context, $settings );
		}

		// Content-type-specific nodes.
		if ( $context->is_singular() ) {
			$this->add_content_node( $data, $context, $settings );
		} elseif ( ( $context->is_tax() || $context->is_category() || $context->is_tag() || $context->is_post_type_archive() )
			&& $settings->get( 'schema.archive_itemlist', true ) ) {
			$this->add_itemlist_node( $data, $context );
		}

		// Archive media schema: scan archive pages for media when enabled.
		if ( ! $context->is_singular() && $settings->get( 'schema.archive_media', false ) ) {
			$this->add_archive_media_schema( $data, $context );
		}

		// Custom JSON-LD appended verbatim (power user escape hatch).
		$custom = trim( $settings->get( 'schema.custom_json_ld', '' ) );
		if ( $custom ) {
			$decoded = json_decode( $custom, true );
			if ( is_array( $decoded ) ) {
				$data['schema'][] = $decoded;
			}
		}
	}

	// -------------------------------------------------------------------------
	// WebSite
	// -------------------------------------------------------------------------

	private function add_website_node( array &$data, MM_Site_Settings $settings ): void {
		$node = [
			'@type' => 'WebSite',
			'@id'   => $this->site_id( 'website' ),
			'url'   => $this->site_url(),
			'name'  => get_bloginfo( 'name' ),
		];
		if ( get_bloginfo( 'description' ) ) {
			$node['description'] = get_bloginfo( 'description' );
		}

		// SearchAction (Sitelinks search box) — disabled by default.
		// Deprecated by Google Nov 2024; still valid schema.org but ignored.
		if ( $settings->get( 'schema.website_searchaction', false ) ) {
			$node['potentialAction'] = [
				'@type'       => 'SearchAction',
				'target'      => [
					'@type'       => 'EntryPoint',
					'urlTemplate' => home_url( '/?s={search_term_string}' ),
				],
				'query-input' => 'required name=search_term_string',
			];
		}

		$this->add_node( $data, $node );

		// SiteNavigationElement: emit when nav menus exist.
		$this->add_navigation_node( $data );
	}

	// -------------------------------------------------------------------------
	// SiteNavigationElement
	// -------------------------------------------------------------------------

	private function add_navigation_node( array &$data ): void {
		$menu = self::get_primary_menu();
		if ( ! $menu || empty( $menu['items'] ) ) {
			return;
		}

		$nav_items = array_map(
			function ( $item ) {
				return [
					'@type'    => 'SiteNavigationElement',
					'name'     => $item['name'],
					'url'      => $item['url'],
					'position' => $item['position'],
				];
			},
			$menu['items']
		);

		$this->add_node(
			$data,
			[
				'@type'   => 'SiteNavigationElement',
				'@id'     => $this->site_id( 'navigation' ),
				'name'    => $menu['name'],
				'hasPart' => $nav_items,
			]
		);

		// Link WebSite node to navigation.
		foreach ( $data['schema'] as &$node ) {
			if ( ( $node['@type'] ?? '' ) === 'WebSite' ) {
				$node['hasPart'] = [ '@id' => $this->site_id( 'navigation' ) ];
				break;
			}
		}
	}

	// -------------------------------------------------------------------------
	// WebPage
	// -------------------------------------------------------------------------

	private function add_webpage_node( array &$data, MM_Page_Context $context, MM_Site_Settings $settings ): void {
		$url   = $this->current_url();
		$title = $data['title'] ?? get_the_title();

		$type = 'WebPage';
		if ( $context->is_singular() ) {
			$post = $context->get_post();
			if ( $post ) {
				// CPT posts use their schema type directly.
				if ( MM_Schema_Post_Types::is_schema_cpt( $post->post_type ) ) {
					$schema_type = MM_Schema_Post_Types::slug_to_type( $post->post_type );
					// Content types get WebPage as the container; the content node is separate.
					if ( in_array( $schema_type, [ 'BlogPosting', 'Article', 'HowTo', 'Product', 'Event', 'Service', 'TouristTrip', 'Vehicle', 'Course' ], true ) ) {
						$type = 'WebPage';
					} else {
						$type = $schema_type;
					}
				} else {
					// Page templates use their schema type directly.
					$template = MM_Schema_Post_Types::get_post_template( $post );
					if ( $template ) {
						$type = MM_Schema_Post_Types::template_to_type( $template ) ?? 'WebPage';
					} else {
						// Regular posts = BlogPosting, pages = WebPage.
						$type = ( 'post' === $post->post_type ) ? 'WebPage' : 'WebPage';
					}
				}
			}
		} elseif ( $context->is_front_page() ) {
			$type = 'WebPage';
		} elseif ( $context->is_author() ) {
			$type = 'ProfilePage';
		} elseif ( $context->is_search() ) {
			$type = 'SearchResultsPage';
		}

		// Non-CreativeWork types (TouristDestination, Event, Service, …) are
		// Places/Intangibles: the WebPage node stays the container and the
		// entity is emitted as a content node, so WebPage-only fields (dates,
		// breadcrumb, primaryImageOfPage) never land on the entity.
		$entity_type = null;
		if ( in_array( $type, self::NON_CREATIVEWORK_TYPES, true ) ) {
			$entity_type = $type;
			$type        = 'WebPage';
		}

		$node = [
			'@type'    => $type,
			'@id'      => $url . '#webpage',
			'url'      => $url,
			'name'     => $title,
			'isPartOf' => [ '@id' => $this->site_id( 'website' ) ],
		];

		if ( $entity_type ) {
			$node['mainEntity'] = [ '@id' => $url . '#' . strtolower( $entity_type ) ];
		}

		// ContactPage: reference the Organization node (business props live there, not on WebPage).
		if ( 'ContactPage' === $type && $context->is_singular() ) {
			$biz = $settings->all_business();
			if ( ! empty( $biz['name'] ) ) {
				$node['name'] = sanitize_text_field( $biz['name'] );
			}
			$node['about'] = [ '@id' => $this->site_id( 'organization' ) ];
		}

		// AboutPage: reference the Organization node (business props live there, not on WebPage).
		if ( 'AboutPage' === $type && $context->is_singular() ) {
			$biz = $settings->all_business();
			if ( ! empty( $biz['name'] ) ) {
				$node['name'] = sanitize_text_field( $biz['name'] );
			}
			if ( ! empty( $biz['description'] ) ) {
				$node['description'] = sanitize_text_field( $biz['description'] );
			}
			$node['about'] = [ '@id' => $this->site_id( 'organization' ) ];
		}

		// Description from meta.
		foreach ( $data['meta'] as $mt ) {
			if ( ( $mt['name'] ?? '' ) === 'description' ) {
				$node['description'] = $mt['content'];
				break;
			}
		}

		// CollectionPage: link to events in the collection.
		if ( 'CollectionPage' === $type && $context->is_singular() ) {
			$post = $context->get_post();
			if ( $post ) {
				$events = get_posts(
					[
						'post_type'      => 'mm_event',
						'post_status'    => 'publish',
						'posts_per_page' => 50,
						'orderby'        => 'date',
						'order'          => 'DESC',
					]
				);
				if ( ! empty( $events ) ) {
					$node['hasPart'] = array_map(
						function ( $e ) {
							return [ '@id' => get_permalink( $e->ID ) . '#event' ];
						},
						$events
					);
				}
			}
		}

		// Breadcrumb reference (added after breadcrumb node is built).
		if ( $settings->get( 'schema.breadcrumbs', true ) ) {
			$node['breadcrumb'] = [ '@id' => $url . '#breadcrumb' ];
		}

		// Date signals (singular posts).
		if ( $context->is_singular() && $context->get_post() ) {
			$post                  = $context->get_post();
			$node['datePublished'] = get_the_date( 'c', $post );
			$node['dateModified']  = get_the_modified_date( 'c', $post );
		}

		// Primary image reference.
		$og_image = $this->get_og_image( $data );
		if ( $og_image ) {
			$node['primaryImageOfPage'] = [ '@id' => $url . '#primaryimage' ];
			$image_node                 = array(
				'@type' => 'ImageObject',
				'@id'   => $url . '#primaryimage',
				'url'   => $og_image['url'],
			);
			// Google Image Metadata requirements — per-image fields only.
			$og_att_id = attachment_url_to_postid( $og_image['url'] );
			if ( $og_att_id ) {
				$creator = (string) get_post_meta( $og_att_id, MM_Metadata::META_CREATOR, true );
				if ( '' !== $creator ) {
					$creator_type          = (string) get_post_meta( $og_att_id, MM_Metadata::META_CREATOR_TYPE, true ) ?: 'Person';
					$image_node['creator'] = [
						'@type' => $creator_type,
						'name'  => $creator,
					]; }
				$copyright = (string) get_post_meta( $og_att_id, MM_Metadata::META_COPYRIGHT, true );
				if ( '' !== $copyright ) {
					$image_node['copyrightNotice'] = $copyright; }
				$license = (string) get_post_meta( $og_att_id, MM_Metadata::META_LICENSE, true );
				if ( '' !== $license ) {
					$image_node['license'] = $license; }
				$acquire = (string) get_post_meta( $og_att_id, MM_Metadata::META_ACQUIRE_LICENSE_PAGE, true );
				if ( '' !== $acquire ) {
					$image_node['acquireLicensePage'] = $acquire; }
				$credit = (string) get_post_meta( $og_att_id, MM_Metadata::META_CREDIT, true );
				if ( '' !== $credit ) {
					$image_node['creditText'] = $credit; }
			}
			// Only emit width/height as QuantitativeValue when valid positive integers.
			if ( ! empty( $og_image['width'] ) && is_numeric( $og_image['width'] ) && (int) $og_image['width'] > 0 ) {
				$image_node['width'] = array(
					'@type'    => 'QuantitativeValue',
					'value'    => (int) $og_image['width'],
					'unitCode' => 'PIX',
				);
			}
			if ( ! empty( $og_image['height'] ) && is_numeric( $og_image['height'] ) && (int) $og_image['height'] > 0 ) {
				$image_node['height'] = array(
					'@type'    => 'QuantitativeValue',
					'value'    => (int) $og_image['height'],
					'unitCode' => 'PIX',
				);
			}
			$this->add_node( $data, $image_node );
		}

		$this->add_node( $data, $node );
	}

	// -------------------------------------------------------------------------
	// BreadcrumbList
	// -------------------------------------------------------------------------

	private function add_breadcrumb_node( array &$data, MM_Page_Context $context, MM_Site_Settings $settings ): void {
		$items = [];
		$pos   = 1;

		// Homepage always first.
		$items[] = $this->crumb( $pos++, get_bloginfo( 'name' ), home_url( '/' ) );

		if ( $context->is_singular() ) {
			$post = $context->get_post();
			if ( $post ) {
				// Parent pages hierarchy.
				$ancestors = array_reverse( get_post_ancestors( $post ) );
				foreach ( $ancestors as $ancestor_id ) {
					$items[] = $this->crumb( $pos++, get_the_title( $ancestor_id ), get_permalink( $ancestor_id ) );
				}
				// Primary category for posts.
				if ( 'post' === $post->post_type ) {
					$cats = get_the_category( $post->ID );
					if ( $cats ) {
						$cat_link = get_term_link( $cats[0] );
						if ( is_string( $cat_link ) ) {
							$items[] = $this->crumb( $pos++, $cats[0]->name, $cat_link );
						}
					}
				}
				// The post itself.
				$meta = $settings->get_post_meta( $post->ID );
				// Read breadcrumb label from CPT meta first, then legacy _mm_meta.
				$label = get_post_meta( $post->ID, 'mm_breadcrumb_label', true );
				if ( ! $label ) {
					$label = ! empty( $meta['breadcrumb_label'] ) ? $meta['breadcrumb_label'] : get_the_title( $post );
				}
				$items[] = $this->crumb( $pos++, $label, get_permalink( $post ) );
			}
		} elseif ( $context->is_tax() || $context->is_category() || $context->is_tag() ) {
			$term = $context->get_term();
			if ( $term ) {
				// Ancestor terms.
				$ancestors = get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' );
				foreach ( array_reverse( $ancestors ) as $ancestor_id ) {
					$ancestor = get_term( $ancestor_id, $term->taxonomy );
					if ( $ancestor && ! is_wp_error( $ancestor ) ) {
						$anc_link = get_term_link( $ancestor );
						if ( is_string( $anc_link ) ) {
							$items[] = $this->crumb( $pos++, $ancestor->name, $anc_link );
						}
					}
				}
				$term_link = get_term_link( $term );
				if ( is_string( $term_link ) ) {
					$items[] = $this->crumb( $pos++, $term->name, $term_link );
				}
			}
		} elseif ( $context->is_post_type_archive() ) {
			$pt      = $context->get_post_type();
			$name    = get_post_type_object( $pt ) ? get_post_type_object( $pt )->labels->name : $pt;
			$url     = get_post_type_archive_link( $pt ) ?: '';
			$items[] = $this->crumb( $pos++, $name, $url );
		} elseif ( $context->is_author() ) {
			$author  = $context->get_author();
			$items[] = $this->crumb( $pos++, $author ? $author->display_name : 'Author', $author ? get_author_posts_url( $author->ID ) : '' );
		}

		if ( count( $items ) <= 1 ) {
			return; // No breadcrumb for homepage alone.
		}

		$url = $this->current_url();
		$this->add_node(
			$data,
			[
				'@type'           => 'BreadcrumbList',
				'@id'             => $url . '#breadcrumb',
				'itemListElement' => $items,
			]
		);
	}

	// -------------------------------------------------------------------------
	// Content nodes (BlogPosting, Article, HowTo, Product, Event, Service, etc.)
	// -------------------------------------------------------------------------

	private function add_content_node( array &$data, MM_Page_Context $context, MM_Site_Settings $settings ): void {
		$post = $context->get_post();
		if ( ! $post ) {
			return;
		}

		// Determine schema type: CPT slug → schema type, or page template → schema type.
		$type = null;
		if ( MM_Schema_Post_Types::is_schema_cpt( $post->post_type ) ) {
			$type = MM_Schema_Post_Types::slug_to_type( $post->post_type );
		}
		if ( ! $type ) {
			$template = MM_Schema_Post_Types::get_post_template( $post );
			if ( $template ) {
				$type = MM_Schema_Post_Types::template_to_type( $template );
			}
		}
		if ( ! $type ) {
			// Regular posts = BlogPosting, pages = WebPage.
			$type = ( 'post' === $post->post_type ) ? 'BlogPosting' : 'WebPage';
		}

		// WebPage and its subtypes (AboutPage, ContactPage, Calendar) are already on the WebPage node; skip.
		if ( in_array( $type, [ 'WebPage', 'WebSite', 'AboutPage', 'ContactPage', 'CollectionPage' ], true ) ) {
			return;
		}

		$url = get_permalink( $post );

		$node = [
			'@type' => $type,
			'@id'   => $url . '#' . strtolower( $type ),
			'url'   => $url,
		];

		if ( in_array( $type, self::NON_CREATIVEWORK_TYPES, true ) ) {
			// Place/Intangible, not CreativeWork: name instead of headline,
			// and no date/isPartOf fields (not in their vocabulary).
			$node['name']             = get_the_title( $post );
			$node['mainEntityOfPage'] = [ '@id' => $url . '#webpage' ];
		} else {
			$node['headline']      = get_the_title( $post );
			$node['datePublished'] = get_the_date( 'c', $post );
			$node['dateModified']  = get_the_modified_date( 'c', $post );
			$node['isPartOf']      = [ '@id' => $url . '#webpage' ];
		}

		// Description.
		foreach ( $data['meta'] as $mt ) {
			if ( ( $mt['name'] ?? '' ) === 'description' ) {
				$node['description'] = $mt['content'];
				break;
			}
		}

		// Image.
		$og_image = $this->get_og_image( $data );
		if ( $og_image ) {
			$node['image'] = [ '@id' => $url . '#primaryimage' ];
		}

		// Author — link to Person node (added by Author module or built inline).
		if ( in_array( $type, [ 'BlogPosting', 'Article' ], true ) ) {
			$author = get_userdata( (int) $post->post_author );
			if ( $author && $settings->get( 'authors.person_schema_posts', true ) ) {
				$node['author']    = [ '@id' => get_author_posts_url( $author->ID ) . '#person' ];
				$node['publisher'] = [ '@id' => $this->site_id( 'organization' ) ];
			}
		}

		// Merge per-post schema field overrides (Event dates, prices, addresses, etc.).
		// Read from CPT meta first, then legacy _mm_meta schema_fields.
		$schema_fields = [];
		if ( MM_Schema_Post_Types::is_schema_cpt( $post->post_type ) ) {
			$cpt_fields = get_post_meta( $post->ID, 'mm_schema_fields', true );
			if ( is_array( $cpt_fields ) ) {
				$schema_fields = $cpt_fields;
			}
		}
		if ( empty( $schema_fields ) ) {
			$post_meta     = $settings->get_post_meta( $post->ID );
			$schema_fields = $post_meta['schema_fields'] ?? [];
		}
		if ( 'Product' === $type && $this->is_woocommerce_active() ) {
			$wc_data = $this->get_woocommerce_product_data( $post->ID );
			if ( ! empty( $wc_data ) ) {
				$additions = MM_Schema_Types::build_node_additions( $schema_fields, $type );
				// WC data is base, manual overrides merge on top.
				$node = array_merge( $node, $wc_data, $additions );
			} else {
				// WC product not found — fall back to manual fields only.
				if ( ! empty( $schema_fields ) ) {
					$additions = MM_Schema_Types::build_node_additions( $schema_fields, $type );
					if ( ! empty( $additions ) ) {
						$node = array_merge( $node, $additions );
					}
				}
			}
		} elseif ( ! empty( $schema_fields ) ) {
			$additions = MM_Schema_Types::build_node_additions( $schema_fields, $type );
			if ( ! empty( $additions ) ) {
				$node = array_merge( $node, $additions );
			}
		}

		// Service: add areaServed and provider from business profile.
		if ( 'Service' === $type ) {
			$service_areas = $settings->get_business( 'service_areas', [] );
			if ( ! empty( $service_areas ) && is_array( $service_areas ) ) {
				$node['areaServed'] = array_map(
					function ( $area ) {
						return [
							'@type' => 'City',
							'name'  => sanitize_text_field( $area ),
						];
					},
					array_values( $service_areas )
				);
			}
			$node['provider'] = [ '@id' => $this->site_id( 'organization' ) ];
		}

		// TouristTrip: merge vessel and destination relationships.
		if ( 'TouristTrip' === $type ) {
			// Vessel reference.
			$vessel_id = (int) get_post_meta( $post->ID, '_mm_vessel_id', true );
			if ( $vessel_id && get_post_status( $vessel_id ) === 'publish' ) {
				$vessel_url = get_permalink( $vessel_id );
				// Vessel reference: 'vehicle' is not a valid TouristTrip property; omit.
			}
			// Destination reference.
			$dest_id = (int) get_post_meta( $post->ID, '_mm_destination_id', true );
			if ( $dest_id && get_post_status( $dest_id ) === 'publish' ) {
				$dest_url          = get_permalink( $dest_id );
				$node['itinerary'] = [
					'@type'           => 'ItemList',
					'itemListElement' => [
						[
							'@type'    => 'ListItem',
							'position' => 1,
							'item'     => [ '@id' => $dest_url . '#touristdestination' ],
						],
					],
				];
			}
		}

		$this->add_node( $data, $node );
	}

	// -------------------------------------------------------------------------
	// ItemList (taxonomy archives)
	// -------------------------------------------------------------------------

	private function add_itemlist_node( array &$data, MM_Page_Context $context ): void {
		global $wp_query;
		$posts = $wp_query->posts ?? [];
		if ( empty( $posts ) ) {
			return;
		}

		$items = [];
		$pos   = 1;
		foreach ( $posts as $post ) {
			$items[] = [
				'@type'    => 'ListItem',
				'position' => $pos++,
				'url'      => get_permalink( $post ),
				'name'     => get_the_title( $post ),
			];
		}

		$name = '';
		$url  = '';
		if ( $context->is_post_type_archive() ) {
			$pt   = $context->get_post_type();
			$name = get_post_type_object( $pt ) ? get_post_type_object( $pt )->labels->name : $pt;
			$url  = get_post_type_archive_link( $pt ) ?: '';
		} else {
			$term = $context->get_term();
			if ( ! $term ) {
				return;
			}
			$name = $term->name;
			$url  = get_term_link( $term );
			$url  = is_string( $url ) ? $url : '';
		}

		$this->add_node(
			$data,
			[
				'@type'           => 'ItemList',
				'@id'             => $url . '#itemlist',
				'name'            => $name,
				'itemListElement' => $items,
			]
		);
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function crumb( int $pos, string $name, string $url ): array {
		return [
			'@type'    => 'ListItem',
			'position' => $pos,
			'name'     => $name,
			'item'     => $url,
		];
	}

	private function current_url(): string {
		// Canonical URL for singular content: REQUEST_URI carries query
		// strings (?utm=...) that would make @ids unstable and dangle the
		// cross-references built from get_permalink().
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post ) {
				return get_permalink( $post );
			}
		}
		return home_url( ( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/' ) );
	}

	private function get_og_image( array $data ): ?array {
		foreach ( $data['meta'] as $mt ) {
			if ( ( $mt['property'] ?? '' ) === 'og:image' && $mt['content'] ) {
				$img = [
					'url'    => $mt['content'],
					'width'  => 0,
					'height' => 0,
				];
				foreach ( $data['meta'] as $m2 ) {
					if ( ( $m2['property'] ?? '' ) === 'og:image:width' ) {
						$img['width'] = (int) $m2['content']; }
					if ( ( $m2['property'] ?? '' ) === 'og:image:height' ) {
						$img['height'] = (int) $m2['content']; }
				}
				return $img;
			}
		}
		return null;
	}

	// -------------------------------------------------------------------------
	// WooCommerce integration
	// -------------------------------------------------------------------------

	/**
	 * Check if WooCommerce is active.
	 */
	private function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) || function_exists( 'WC' );
	}

	/**
	 * Pull normalized Product schema data from WooCommerce product meta.
	 *
	 * Returns an array suitable for merging into a JSON-LD Product node.
	 * Only includes fields that have actual values in WooCommerce.
	 *
	 * @param int $post_id Product post ID.
	 * @return array<string, mixed>
	 */
	private function get_woocommerce_product_data( int $post_id ): array {
		if ( ! $this->is_woocommerce_active() ) {
			return [];
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return [];
		}

		$out = [];

		// Price.
		$regular = $product->get_regular_price();
		$sale    = $product->get_sale_price();
		$price   = ( '' !== $sale && false !== $sale ) ? $sale : $regular;
		if ( '' !== $price && false !== $price ) {
			$out['offers'] = [
				'@type'         => 'Offer',
				'price'         => $price,
				'priceCurrency' => get_woocommerce_currency(),
			];

			// Availability.
			$stock = $product->get_stock_status();
			$map   = [
				'instock'     => 'InStock',
				'outofstock'  => 'OutOfStock',
				'onbackorder' => 'PreOrder',
			];
			if ( isset( $map[ $stock ] ) ) {
				$out['offers']['availability'] = 'https://schema.org/' . $map[ $stock ];
			}

			// SKU.
			$sku = $product->get_sku();
			if ( $sku ) {
				$out['offers']['sku'] = $sku;
			}
		}

		// Brand — from _brand meta or pa_brand attribute.
		$brand = $product->get_meta( '_brand' );
		if ( ! $brand ) {
			$attrs = $product->get_attributes();
			if ( isset( $attrs['pa_brand'] ) ) {
				$terms = $attrs['pa_brand']->get_terms();
				if ( $terms && ! is_wp_error( $terms ) ) {
					$brand = $terms[0]->name;
				}
			}
		}
		if ( $brand ) {
			$out['brand'] = [
				'@type' => 'Brand',
				'name'  => $brand,
			];
		}

		return $out;
	}

	// -------------------------------------------------------------------------
	// Media schema — content-based detection
	// -------------------------------------------------------------------------

	/**
	 * Scan post content for actual media elements and emit schema nodes.
	 *
	 * Only media that is present in the rendered HTML gets schema output.
	 * This prevents manipulation signals for media that doesn't exist on the page.
	 */
	private function add_media_schema( array &$data, MM_Page_Context $context ): void {
		$post = $context->get_post();
		if ( ! $post ) {
			return;
		}

		// Attachment pages: the media IS the page content.
		if ( 'attachment' === $post->post_type ) {
			$this->add_attachment_page_schema( $data, $post );
			return;
		}

		// Singular posts/pages: scan content for media elements.
		$media = MM_Media_Detector::scan_content( $post->post_content );

		foreach ( $media as $item ) {
			switch ( $item['type'] ) {
				case 'image':
					$this->add_image_schema( $data, $item, $post );
					break;
				case 'video':
					$this->add_video_schema( $data, $item, $post );
					break;
				case 'audio':
					$this->add_audio_schema( $data, $item, $post );
					break;
				case 'document':
					$this->add_document_schema( $data, $item );
					break;
			}
		}

		// Featured image: add schema if present on page and not already added from content.
		$this->add_featured_image_schema( $data, $post, $media );
	}

	/**
	 * Emit ImageObject schema for featured image if present on page.
	 */
	private function add_featured_image_schema( array &$data, \WP_Post $post, array $content_media ): void {
		$thumb_id = (int) get_post_thumbnail_id( $post->ID );
		if ( ! $thumb_id ) {
			return;
		}

		$thumb_url = wp_get_attachment_url( $thumb_id );
		if ( ! $thumb_url ) {
			return;
		}

		// Check if this image was already added from content scanning.
		foreach ( $content_media as $item ) {
			if ( isset( $item['attachment_id'] ) && $item['attachment_id'] === $thumb_id ) {
				return; // Already added.
			}
			if ( isset( $item['url'] ) && $item['url'] === $thumb_url ) {
				return; // Already added.
			}
		}

		// Add featured image schema.
		$src  = wp_get_attachment_image_src( $thumb_id, 'full' );
		$item = [
			'type'          => 'image',
			'url'           => $thumb_url,
			'attachment_id' => $thumb_id,
			'width'         => $src ? $src[1] : 0,
			'height'        => $src ? $src[2] : 0,
			'alt'           => (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ),
			'caption'       => trim( get_post( $thumb_id )->post_excerpt ),
		];

		$this->add_image_schema( $data, $item, $post );
	}

	/**
	 * Emit ImageObject schema for featured images on archive pages.
	 */
	private function add_archive_media_schema( array &$data, MM_Page_Context $context ): void {
		global $wp_query;

		if ( ! $wp_query->have_posts() ) {
			return;
		}

		$added_ids = [];

		foreach ( $wp_query->posts as $query_post ) {
			$post = get_post( $query_post );

			if ( ! $post ) {
				continue;
			}

			$thumb_id = (int) get_post_thumbnail_id( $post->ID );
			if ( ! $thumb_id || in_array( $thumb_id, $added_ids, true ) ) {
				continue;
			}

			$thumb_url = wp_get_attachment_url( $thumb_id );
			if ( ! $thumb_url ) {
				continue;
			}

			$src  = wp_get_attachment_image_src( $thumb_id, 'full' );
			$item = [
				'type'          => 'image',
				'url'           => $thumb_url,
				'attachment_id' => $thumb_id,
				'width'         => $src ? $src[1] : 0,
				'height'        => $src ? $src[2] : 0,
				'alt'           => (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ),
				'caption'       => trim( get_post( $thumb_id )->post_excerpt ),
			];

			$this->add_image_schema( $data, $item, $post );
			$added_ids[] = $thumb_id;
		}
	}

	/**
	 * Emit schema for an attachment page (the media IS the page).
	 */
	private function add_attachment_page_schema( array &$data, \WP_Post $post ): void {
		$mime = (string) get_post_mime_type( $post->ID );
		$url  = wp_get_attachment_url( $post->ID );
		if ( ! $url ) {
			return;
		}

		if ( MM_Metadata::is_video_mime( $mime ) ) {
			$this->add_video_schema(
				$data,
				[
					'type'          => 'video',
					'url'           => $url,
					'attachment_id' => $post->ID,
					'duration'      => (int) get_post_meta( $post->ID, MM_Metadata::META_DURATION, true ),
				],
				$post
			);
		} elseif ( MM_Metadata::is_audio_mime( $mime ) ) {
			$this->add_audio_schema(
				$data,
				[
					'type'          => 'audio',
					'url'           => $url,
					'attachment_id' => $post->ID,
					'duration'      => (int) get_post_meta( $post->ID, MM_Metadata::META_DURATION, true ),
				],
				$post
			);
		} elseif ( MM_Metadata::is_pdf_mime( $mime ) ) {
			$this->add_document_schema(
				$data,
				[
					'type'          => 'document',
					'url'           => $url,
					'attachment_id' => $post->ID,
				]
			);
		} elseif ( wp_attachment_is_image( $post->ID ) ) {
			$src = wp_get_attachment_image_src( $post->ID, 'full' );
			if ( $src ) {
				$this->add_image_schema(
					$data,
					[
						'type'          => 'image',
						'url'           => $src[0],
						'attachment_id' => $post->ID,
						'width'         => $src[1],
						'height'        => $src[2],
						'alt'           => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
						'caption'       => trim( $post->post_excerpt ),
					],
					$post
				);
			}
		}
	}

	/**
	 * Emit an ImageObject schema node for a detected image.
	 */
	private function add_image_schema( array &$data, array $item, \WP_Post $post ): void {
		$meta = static fn( string $key ): string => (string) get_post_meta( $item['attachment_id'], $key, true );

		// Check if media is protected (S-10): use watermarked preview for schema.
		$is_protected = 'yes' === get_post_meta( $item['attachment_id'], '_mm_media_protected', true );
		$schema_url   = $item['url'];
		if ( $is_protected ) {
			$preview_url = get_post_meta( $item['attachment_id'], '_mm_media_watermarked_url', true );
			if ( $preview_url ) {
				$schema_url = $preview_url;
			}
		}

		$node = [
			'@type'      => 'ImageObject',
			'@id'        => $item['url'] . '#image',
			'url'        => $schema_url,
			'contentUrl' => $schema_url,
		];

		// Google Image Metadata requirements — sourced from per-image fields only.
		$license = $meta( MM_Metadata::META_LICENSE );
		if ( '' !== $license ) {
			$node['license'] = $license;
		}
		$acquire = $meta( MM_Metadata::META_ACQUIRE_LICENSE_PAGE );
		if ( '' !== $acquire ) {
			$node['acquireLicensePage'] = $acquire;
		}
		$credit = $meta( MM_Metadata::META_CREDIT );
		if ( '' !== $credit ) {
			$node['creditText'] = $credit;
		}

		if ( $item['width'] && is_numeric( $item['width'] ) && (int) $item['width'] > 0 ) {
			$node['width'] = array(
				'@type'    => 'QuantitativeValue',
				'value'    => (int) $item['width'],
				'unitCode' => 'PIX',
			);
		}
		if ( $item['height'] && is_numeric( $item['height'] ) && (int) $item['height'] > 0 ) {
			$node['height'] = array(
				'@type'    => 'QuantitativeValue',
				'value'    => (int) $item['height'],
				'unitCode' => 'PIX',
			);
		}

		// Enrich from attachment metadata.
		if ( $item['attachment_id'] ) {
			$headline = $meta( MM_Metadata::META_HEADLINE );
			$name     = '' !== $headline ? $headline : trim( $post->post_title );
			if ( '' !== $name ) {
				$node['name'] = $name;
			}

			if ( '' !== $item['alt'] ) {
				$node['alternativeHeadline'] = $item['alt'];
			}
			if ( '' !== $item['caption'] ) {
				$node['caption'] = $item['caption'];
			}

			// Attribution — per-image fields only. NEVER auto-derived.
			// Attribution is a human-in-the-loop management task via bulk actions.
			// Third-party media exists on our sites — auto-attribution is illegal.
			// The bulk action (Set Image Licensing) is the management tool.
			// Using it is a regular management task, not automation.
			$creator = $meta( MM_Metadata::META_CREATOR );
			if ( '' !== $creator ) {
				$creator_type    = $meta( MM_Metadata::META_CREATOR_TYPE ) ?: 'Person';
				$node['creator'] = [
					'@type' => $creator_type,
					'name'  => $creator,
				];
			}
			$copyright = $meta( MM_Metadata::META_COPYRIGHT );
			if ( '' !== $copyright ) {
				$node['copyrightNotice'] = $copyright;
			}
			$owner = $meta( MM_Metadata::META_OWNER );
			if ( '' !== $owner ) {
				$node['copyrightHolder'] = [
					'@type' => 'Organization',
					'name'  => $owner,
				];
			}

			// Classification.
			$keywords = $meta( MM_Metadata::META_KEYWORDS );
			if ( '' !== $keywords ) {
				$kw = array_values( array_filter( array_map( 'trim', explode( ';', $keywords ) ) ) );
				if ( $kw ) {
					$node['keywords'] = $kw;
				}
			}

			// Date.
			$date = $meta( MM_Metadata::META_DATE );
			if ( '' !== $date ) {
				$node['dateCreated'] = $date;
			}

			// Location.
			$this->add_location_to_node( $node, $item['attachment_id'] );

			// Thumbnail (medium size if different from full).
			$thumb = wp_get_attachment_image_src( $item['attachment_id'], 'medium' );
			if ( $thumb && $thumb[0] !== $item['url'] ) {
				$node['thumbnail'] = [
					'@type' => 'ImageObject',
					'url'   => $thumb[0],
				];
			}
		} else {
			// Minimal schema from HTML only.
			$node['name'] = $item['alt'] ?: basename( wp_parse_url( $item['url'], PHP_URL_PATH ) );
		}

		$this->add_node( $data, $node );
	}

	/**
	 * Emit a VideoObject schema node for a detected video.
	 */
	private function add_video_schema( array &$data, array $item, \WP_Post $post ): void {
		$meta = static fn( string $key ): string => (string) get_post_meta( $item['attachment_id'], $key, true );

		// Check if media is protected (S-10): use watermarked preview for schema.
		$is_protected = 'yes' === get_post_meta( $item['attachment_id'], '_mm_media_protected', true );
		$schema_url   = $item['url'];
		if ( $is_protected ) {
			$preview_url = get_post_meta( $item['attachment_id'], '_mm_media_watermarked_url', true );
			if ( $preview_url ) {
				$schema_url = $preview_url;
			}
		}

		$node = [
			'@type'      => 'VideoObject',
			'@id'        => $item['url'] . '#video',
			'url'        => $schema_url,
			'contentUrl' => $schema_url,
			'uploadDate' => gmdate( 'Y-m-d', strtotime( $post->post_date_gmt ) ),
		];

		if ( $item['attachment_id'] ) {
			$headline = $meta( MM_Metadata::META_HEADLINE );
			$name     = '' !== $headline ? $headline : trim( $post->post_title );
			if ( '' !== $name ) {
				$node['name'] = $name;
			}

			$description = trim( $post->post_excerpt );
			if ( '' !== $description ) {
				$node['description'] = $description;
			}

			// Duration (ISO 8601).
			if ( $item['duration'] > 0 ) {
				$node['duration'] = $this->seconds_to_iso_duration( $item['duration'] );
			}

			// Thumbnail.
			$thumb_id  = (int) get_post_thumbnail_id( $item['attachment_id'] );
			$thumb_src = $thumb_id ? wp_get_attachment_image_src( $thumb_id, 'medium' ) : false;
			if ( $thumb_src ) {
				$node['thumbnailUrl'] = $thumb_src[0];
			}

			// Keywords.
			$keywords = $meta( MM_Metadata::META_KEYWORDS );
			if ( '' !== $keywords ) {
				$kw = array_values( array_filter( array_map( 'trim', explode( ';', $keywords ) ) ) );
				if ( $kw ) {
					$node['keywords'] = implode( ', ', array_slice( $kw, 0, 32 ) );
				}
			}
		} else {
			$node['name'] = basename( wp_parse_url( $item['url'], PHP_URL_PATH ) );
		}

		$this->add_node( $data, $node );
	}

	/**
	 * Emit an AudioObject schema node for a detected audio file.
	 */
	private function add_audio_schema( array &$data, array $item, \WP_Post $post ): void {
		$meta = static fn( string $key ): string => (string) get_post_meta( $item['attachment_id'], $key, true );

		$mime = $item['attachment_id']
			? (string) get_post_mime_type( $item['attachment_id'] )
			: 'audio/mpeg';

		// Check if media is protected (S-10): use watermarked preview for schema.
		$is_protected = 'yes' === get_post_meta( $item['attachment_id'], '_mm_media_protected', true );
		$schema_url   = $item['url'];
		if ( $is_protected ) {
			$preview_url = get_post_meta( $item['attachment_id'], '_mm_media_watermarked_url', true );
			if ( $preview_url ) {
				$schema_url = $preview_url;
			}
		}

		$node = [
			'@type'          => 'AudioObject',
			'@id'            => $item['url'] . '#audio',
			'url'            => $schema_url,
			'contentUrl'     => $schema_url,
			'encodingFormat' => $mime,
		];

		if ( $item['attachment_id'] ) {
			$headline = $meta( MM_Metadata::META_HEADLINE );
			$name     = '' !== $headline ? $headline : trim( $post->post_title );
			if ( '' !== $name ) {
				$node['name'] = $name;
			}

			$description = trim( $post->post_excerpt );
			if ( '' !== $description ) {
				$node['description'] = $description;
			}

			if ( $item['duration'] > 0 ) {
				$node['duration'] = $this->seconds_to_iso_duration( $item['duration'] );
			}

			$copyright = $meta( MM_Metadata::META_COPYRIGHT );
			if ( '' !== $copyright ) {
				$node['copyrightNotice'] = $copyright;
			}
		} else {
			$node['name'] = basename( wp_parse_url( $item['url'], PHP_URL_PATH ) );
		}

		$this->add_node( $data, $node );
	}

	/**
	 * Emit a DigitalDocument schema node for a detected PDF.
	 */
	private function add_document_schema( array &$data, array $item ): void {
		// Check if media is protected (S-10): use watermarked preview for schema.
		$is_protected = 'yes' === get_post_meta( $item['attachment_id'] ?? 0, '_mm_media_protected', true );
		$schema_url   = $item['url'];
		if ( $is_protected ) {
			$preview_url = get_post_meta( $item['attachment_id'], '_mm_media_watermarked_url', true );
			if ( $preview_url ) {
				$schema_url = $preview_url;
			}
		}

		$node = [
			'@type'          => 'DigitalDocument',
			'@id'            => $item['url'] . '#document',
			'url'            => $schema_url,
			'contentUrl'     => $schema_url,
			'encodingFormat' => 'application/pdf',
		];

		if ( $item['attachment_id'] ) {
			$att = get_post( $item['attachment_id'] );
			if ( $att ) {
				$headline = (string) get_post_meta( $item['attachment_id'], MM_Metadata::META_HEADLINE, true );
				$name     = '' !== $headline ? $headline : trim( $att->post_title );
				if ( '' !== $name ) {
					$node['name'] = $name;
				}
				$description = trim( $att->post_excerpt );
				if ( '' !== $description ) {
					$node['description'] = $description;
				}
			}
		} else {
			$node['name'] = basename( wp_parse_url( $item['url'], PHP_URL_PATH ) );
		}

		$this->add_node( $data, $node );
	}

	// -------------------------------------------------------------------------
	// Media schema helpers
	// -------------------------------------------------------------------------

	private function add_location_to_node( array &$node, int $attachment_id ): void {
		$lat     = (string) get_post_meta( $attachment_id, MM_Metadata::META_GPS_LAT, true );
		$lon     = (string) get_post_meta( $attachment_id, MM_Metadata::META_GPS_LON, true );
		$alt_m   = (string) get_post_meta( $attachment_id, MM_Metadata::META_GPS_ALT, true );
		$city    = (string) get_post_meta( $attachment_id, MM_Metadata::META_CITY, true );
		$state   = (string) get_post_meta( $attachment_id, MM_Metadata::META_STATE, true );
		$country = (string) get_post_meta( $attachment_id, MM_Metadata::META_COUNTRY, true );

		$loc_parts = array_filter( [ $city, $state, $country ] );

		if ( '' !== $lat && '' !== $lon ) {
			$geo = [
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $lat,
				'longitude' => (float) $lon,
			];
			if ( '' !== $alt_m ) {
				$geo['elevation'] = (float) $alt_m;
			}
			$place = [
				'@type' => 'Place',
				'geo'   => $geo,
			];
			if ( $loc_parts ) {
				$place['name'] = implode( ', ', $loc_parts );
			}
			$node['locationCreated'] = $place;
			$node['contentLocation'] = $place;
		} elseif ( $loc_parts ) {
			$place                   = [
				'@type' => 'Place',
				'name'  => implode( ', ', $loc_parts ),
			];
			$node['locationCreated'] = $place;
			$node['contentLocation'] = $place;
		}
	}

	private function seconds_to_iso_duration( int $seconds ): string {
		$h = (int) floor( $seconds / 3600 );
		$m = (int) floor( ( $seconds % 3600 ) / 60 );
		$s = $seconds % 60;
		$d = 'PT';
		if ( $h ) {
			$d .= $h . 'H'; }
		if ( $m ) {
			$d .= $m . 'M'; }
		if ( $s || ( ! $h && ! $m ) ) {
			$d .= $s . 'S'; }
		return $d;
	}
}
