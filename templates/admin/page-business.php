<?php
/**
 * Admin tab — Business Profile.
 *
 * @var MM_Site_Settings $settings
 */
defined( 'ABSPATH' ) || exit;
$b   = $settings->get_business();
$opt = MM_META_OPT_BUSINESS;

// Verify the last save actually landed: compare the stored option against
// the fingerprint the sanitizer left. A mismatch means the write failed and
// "Settings saved." would be a false positive.
$save_fp = get_transient( 'mm_business_save_fingerprint' );
if ( false !== $save_fp && isset( $_GET['settings-updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	delete_transient( 'mm_business_save_fingerprint' );
	if ( $save_fp !== md5( wp_json_encode( (array) get_option( MM_META_OPT_BUSINESS, [] ) ) ) ) {
		echo '<div class="notice notice-error"><p><strong>Verification failed:</strong> the Business Profile settings were NOT written to the database — your changes were not saved. Retry the save; if this keeps happening, check the database.</p></div>';
	}
}

$business_types = MM_Mod_Local::get_business_types();

// Opening hours skeleton (7 rows if none saved)
$hours         = $b['hours'] ?? [];
$hour_defaults = [
	[
		'days'   => [ 'Monday' ],
		'open'   => '09:00',
		'close'  => '17:00',
		'closed' => false,
	],
	[
		'days'   => [ 'Tuesday' ],
		'open'   => '09:00',
		'close'  => '17:00',
		'closed' => false,
	],
	[
		'days'   => [ 'Wednesday' ],
		'open'   => '09:00',
		'close'  => '17:00',
		'closed' => false,
	],
	[
		'days'   => [ 'Thursday' ],
		'open'   => '09:00',
		'close'  => '17:00',
		'closed' => false,
	],
	[
		'days'   => [ 'Friday' ],
		'open'   => '09:00',
		'close'  => '17:00',
		'closed' => false,
	],
	[
		'days'   => [ 'Saturday' ],
		'open'   => '',
		'close'  => '',
		'closed' => true,
	],
	[
		'days'   => [ 'Sunday' ],
		'open'   => '',
		'close'  => '',
		'closed' => true,
	],
];
// Skeleton only when hours were never saved. An explicitly cleared table
// (hours stored as an empty array) must reload as an empty table — the save
// worked; reskeletoning made the edit look lost.
$raw_business = get_option( MM_META_OPT_BUSINESS, null );
if ( ! is_array( $raw_business ) || ! isset( $raw_business['hours'] ) || ! is_array( $raw_business['hours'] ) ) {
	$hours = $hour_defaults;
}
?>

<div class="mm-meta-panel" id="page-business">

	<h2>Business Identity</h2>
	<p class="description">Used for LocalBusiness schema, Open Graph <code>business.business</code> tags, and site-wide rich results.</p>

	<table class="form-table gcm-form-table">
		<tr>
			<th><label for="gcm_biz_name">Business Name</label></th>
			<td>
				<input type="text" id="gcm_biz_name" name="<?php echo esc_attr( $opt ); ?>[name]"
					value="<?php echo esc_attr( $b['name'] ); ?>" class="regular-text">
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_type">Business Type</label></th>
			<td>
				<select id="gcm_biz_type" name="<?php echo esc_attr( $opt ); ?>[type]">
					<option value="Organization" <?php selected( $b['type'], 'Organization' ); ?>>Organization (generic)</option>
					<option value="LocalBusiness" <?php selected( $b['type'], 'LocalBusiness' ); ?>>LocalBusiness (generic)</option>
					<?php foreach ( $business_types as $group_label => $subtypes ) : ?>
						<optgroup label="<?php echo esc_attr( $group_label ); ?>">
							<?php foreach ( $subtypes as $slug => $label ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $b['type'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</optgroup>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_logo">Logo</label></th>
			<td>
				<div class="gcm-media-picker" data-target="gcm_biz_logo_id" data-preview="gcm_biz_logo_preview">
					<input type="hidden" id="gcm_biz_logo_id" name="<?php echo esc_attr( $opt ); ?>[logo_id]" value="<?php echo (int) ( $b['logo_id'] ?? 0 ); ?>">
					<input type="text"   id="gcm_biz_logo_url" name="<?php echo esc_attr( $opt ); ?>[logo_url]" value="<?php echo esc_attr( $b['logo_url'] ?? '' ); ?>" class="large-text" placeholder="URL or pick from media library">
					<button type="button" class="button gcm-btn-pick-media">Choose Image</button>
					<?php if ( ! empty( $b['logo_url'] ) ) : ?>
						<img id="gcm_biz_logo_preview" src="<?php echo esc_url( $b['logo_url'] ); ?>" class="gcm-image-preview" style="max-height:60px;display:block;margin-top:8px;">
					<?php else : ?>
						<img id="gcm_biz_logo_preview" src="" class="gcm-image-preview" style="max-height:60px;display:none;margin-top:8px;">
					<?php endif; ?>
				</div>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_phone">Phone</label></th>
			<td>
				<input type="text" id="gcm_biz_phone" name="<?php echo esc_attr( $opt ); ?>[phone]"
					value="<?php echo esc_attr( $b['phone'] ?? '' ); ?>" class="regular-text" placeholder="+1 (555) 000-0000">
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_email">Email</label></th>
			<td>
				<input type="email" id="gcm_biz_email" name="<?php echo esc_attr( $opt ); ?>[email]"
					value="<?php echo esc_attr( $b['email'] ?? '' ); ?>" class="regular-text">
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_price">Price Range</label></th>
			<td>
				<select id="gcm_biz_price" name="<?php echo esc_attr( $opt ); ?>[price_range]">
					<?php foreach ( [ '', '$', '$$', '$$$', '$$$$' ] as $p ) : ?>
						<option value="<?php echo esc_attr( $p ); ?>" <?php selected( $b['price_range'] ?? '', $p ); ?>><?php echo $p ? esc_html( $p ) : '— not set —'; ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_description">Business Description</label></th>
			<td>
				<textarea id="gcm_biz_description" name="<?php echo esc_attr( $opt ); ?>[description]" rows="4" class="large-text" placeholder="Describe your business — used for AboutPage schema and meta description"><?php echo esc_textarea( $b['description'] ?? '' ); ?></textarea>
				<p class="description">Used for AboutPage schema, LocalBusiness <code>description</code>, and meta description tag.</p>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_founding_date">Founding Date</label></th>
			<td>
				<input type="date" id="gcm_biz_founding_date" name="<?php echo esc_attr( $opt ); ?>[founding_date]"
					value="<?php echo esc_attr( $b['founding_date'] ?? '' ); ?>" class="regular-text">
				<p class="description">Optional. Used in Organization/LocalBusiness schema.</p>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_biz_number_of_employees">Number of Employees</label></th>
			<td>
				<input type="text" id="gcm_biz_number_of_employees" name="<?php echo esc_attr( $opt ); ?>[number_of_employees]"
					value="<?php echo esc_attr( $b['number_of_employees'] ?? '' ); ?>" class="regular-text" placeholder="e.g. 5-10">
				<p class="description">Optional. Used in Organization schema.</p>
			</td>
		</tr>
		<tr>
			<th>Payment Accepted</th>
			<td>
				<?php
				$payment_methods = [ 'Cash', 'Check', 'Credit Card', 'Debit Card', 'Invoice', 'PayPal', 'Apple Pay', 'Google Pay', 'Venmo' ];
				$accepted        = (array) ( $b['payment_accepted'] ?? [] );
				foreach ( $payment_methods as $method ) :
					?>
					<label style="display:inline-block;margin-right:16px;margin-bottom:4px">
						<input type="checkbox"
							name="<?php echo esc_attr( $opt ); ?>[payment_accepted][]"
							value="<?php echo esc_attr( $method ); ?>"
							<?php checked( in_array( $method, $accepted, true ) ); ?>>
						<?php echo esc_html( $method ); ?>
					</label>
				<?php endforeach; ?>
				<p class="description">Emitted as <code>paymentAccepted</code> in LocalBusiness schema.</p>
			</td>
		</tr>
	</table>

	<h2>Address &amp; Location</h2>
	<table class="form-table gcm-form-table">
		<?php $a = $b['address'] ?? []; ?>
		<tr>
			<th><label for="gcm_addr_street">Street Address</label></th>
			<td><input type="text" id="gcm_addr_street" name="<?php echo esc_attr( $opt ); ?>[address][street]" value="<?php echo esc_attr( $a['street'] ?? '' ); ?>" class="regular-text"></td>
		</tr>
		<tr>
			<th><label for="gcm_addr_city">City</label></th>
			<td><input type="text" id="gcm_addr_city" name="<?php echo esc_attr( $opt ); ?>[address][city]" value="<?php echo esc_attr( $a['city'] ?? '' ); ?>" class="regular-text"></td>
		</tr>
		<tr>
			<th><label for="gcm_addr_state">State / Province</label></th>
			<td><input type="text" id="gcm_addr_state" name="<?php echo esc_attr( $opt ); ?>[address][state]" value="<?php echo esc_attr( $a['state'] ?? '' ); ?>" class="regular-text" placeholder="e.g. NC"></td>
		</tr>
		<tr>
			<th><label for="gcm_addr_zip">ZIP / Postal Code</label></th>
			<td><input type="text" id="gcm_addr_zip" name="<?php echo esc_attr( $opt ); ?>[address][zip]" value="<?php echo esc_attr( $a['zip'] ?? '' ); ?>" class="small-text"></td>
		</tr>
		<tr>
			<th><label for="gcm_addr_country">Country Code</label></th>
			<td><input type="text" id="gcm_addr_country" name="<?php echo esc_attr( $opt ); ?>[address][country]" value="<?php echo esc_attr( $a['country'] ?? 'US' ); ?>" class="small-text" placeholder="US"></td>
		</tr>
		<tr>
			<th><label for="gcm_google_maps_api_key">Google Maps API Key</label></th>
			<td>
				<input type="text" id="gcm_google_maps_api_key" name="<?php echo esc_attr( $opt ); ?>[google_maps_api_key]" value="<?php echo esc_attr( $b['google_maps_api_key'] ?? '' ); ?>" class="regular-text" placeholder="AIza...">
				<p class="description">Coordinates are derived automatically from the business address using the Google Maps Geocoding API.</p>
				<?php if ( ! empty( $b['lat'] ) && ! empty( $b['lng'] ) ) : ?>
				<p class="description">Current coordinates: <code><?php echo esc_html( $b['lat'] . ', ' . $b['lng'] ); ?></code></p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th><label>Business Location Type</label></th>
			<td>
				<label style="display:block;margin-bottom:6px;">
					<input type="radio" name="<?php echo esc_attr( $opt ); ?>[location_type]" value="brick_and_mortar" <?php checked( ( $b['location_type'] ?? 'brick_and_mortar' ) === 'brick_and_mortar' ); ?>>
					<strong>Brick &amp; Mortar</strong> — customers visit this address
				</label>
				<label style="display:block;margin-bottom:6px;">
					<input type="radio" name="<?php echo esc_attr( $opt ); ?>[location_type]" value="service_area" <?php checked( ( $b['location_type'] ?? '' ) === 'service_area' ); ?>>
					<strong>Service Area</strong> — we come to you (mailing address only)
				</label>
				<label style="display:block;">
					<input type="radio" name="<?php echo esc_attr( $opt ); ?>[location_type]" value="none" <?php checked( ( $b['location_type'] ?? '' ) === 'none' ); ?>>
					<strong>No Location</strong> — online-only business or publication (no address shown)
				</label>
				<p class="description">Controls how the address is presented. Service area businesses show the address as mailing-only with no map link. Brick &amp; mortar locations show the full address with map and directions. No Location hides address, map, service areas, and hours entirely.</p>
			</td>
		</tr>
		<tr>
			<th><label>Map Links</label></th>
			<td>
				<?php $map_links = $b['map_links'] ?? []; ?>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[map_links][google]" value="1" <?php checked( ! empty( $map_links['google'] ) ); ?>>
					Google Maps
				</label>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[map_links][bing]" value="1" <?php checked( ! empty( $map_links['bing'] ) ); ?>>
					Bing Maps
				</label>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[map_links][apple]" value="1" <?php checked( ! empty( $map_links['apple'] ) ); ?>>
					Apple Maps
				</label>
				<label style="display:block;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[map_links][geo]" value="1" <?php checked( ! empty( $map_links['geo'] ) ); ?>>
					Geo (device default maps app)
				</label>
				<p class="description">Choose which map links appear on Contact and About pages. All enabled by default.</p>
			</td>
		</tr>
		<tr>
			<th><label>Contact Form</label></th>
			<td>
				<label style="display:block;margin-bottom:8px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[contact_form_enabled]" value="1" <?php checked( ! empty( $b['contact_form_enabled'] ?? true ) ); ?>>
					<strong>Enable contact form on the Contact page</strong>
				</label>

				<table style="margin:8px 0 12px 0;">
					<tr>
						<td style="padding:2px 8px 2px 0;white-space:nowrap;"><label>Delivery Email</label></td>
						<td>
							<p class="description" style="margin:0;">Uses the business email above (<?php echo esc_html( $b['email'] ?: 'not set' ); ?>). <?php esc_html_e( 'Set the business email field to change where submissions are delivered.', 'metamanager' ); ?></p>
						</td>
					</tr>
					<tr>
						<td style="padding:2px 8px 2px 0;white-space:nowrap;"><label for="gcm_cf_subject_prefix">Subject Prefix</label></td>
						<td><input type="text" id="gcm_cf_subject_prefix" name="<?php echo esc_attr( $opt ); ?>[contact_form_subject_prefix]" value="<?php echo esc_attr( $b['contact_form_subject_prefix'] ?? '' ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td>
					</tr>
					<tr>
						<td style="padding:2px 8px 2px 0;white-space:nowrap;"><label for="gcm_cf_submit_text">Submit Text</label></td>
						<td><input type="text" id="gcm_cf_submit_text" name="<?php echo esc_attr( $opt ); ?>[contact_form_submit_text]" value="<?php echo esc_attr( $b['contact_form_submit_text'] ?? 'Submit' ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<td style="padding:2px 8px 2px 0;white-space:nowrap;"><label for="gcm_cf_tos_page">Terms of Service Page</label></td>
						<td>
							<?php
							wp_dropdown_pages(
								[
									'name'              => esc_attr( $opt ) . '[contact_form_tos_page_id]',
									'id'                => 'gcm_cf_tos_page',
									'selected'          => (int) ( $b['contact_form_tos_page_id'] ?? 0 ),
									'show_option_none'  => '— Select Page —',
									'option_none_value' => 0,
								]
							);
							?>
							<p class="description" style="margin:2px 0 0;">Linked from the form agreement checkbox. Privacy Policy uses WordPress core settings.</p>
						</td>
					</tr>
					<tr>
						<td style="padding:2px 8px 2px 0;white-space:nowrap;"><label for="gcm_cf_rc_site">reCAPTCHA Site Key</label></td>
						<td><input type="text" id="gcm_cf_rc_site" name="<?php echo esc_attr( $opt ); ?>[contact_form_recaptcha_site]" value="<?php echo esc_attr( $b['contact_form_recaptcha_site'] ?? '' ); ?>" class="regular-text" placeholder="6L..."></td>
					</tr>
					<tr>
						<td style="padding:2px 8px 2px 0;white-space:nowrap;"><label for="gcm_cf_rc_secret">reCAPTCHA Secret Key</label></td>
						<td>
							<input type="password" id="gcm_cf_rc_secret" name="<?php echo esc_attr( $opt ); ?>[contact_form_recaptcha_secret]" value="<?php echo esc_attr( $b['contact_form_recaptcha_secret'] ?? '' ); ?>" class="regular-text" placeholder="6L...">
							<p class="description" style="margin:2px 0 0;">v2 Invisible. From <a href="https://www.google.com/recaptcha" target="_blank" rel="noopener">Google reCAPTCHA</a>.</p>
						</td>
					</tr>
				</table>

				<p class="description" style="margin-bottom:4px;"><strong>Display buttons on Contact page:</strong></p>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_phone]" value="1" <?php checked( ! empty( $b['show_phone'] ?? true ) ); ?>>
					Show phone / click-to-call button
				</label>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_sms]" value="1" <?php checked( ! empty( $b['show_sms'] ) ); ?>>
					Show SMS / text button
				</label>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_email]" value="1" <?php checked( ! empty( $b['show_email'] ?? true ) ); ?>>
					Show email button
				</label>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_vcard]" value="1" <?php checked( ! empty( $b['show_vcard'] ?? true ) ); ?>>
					Show vCard (.vcf) download button
				</label>
				<label style="display:block;margin-bottom:4px;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_json]" value="1" <?php checked( ! empty( $b['show_json'] ?? true ) ); ?>>
					Show JSON contact download button
				</label>
				<label style="display:block;">
					<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_csv]" value="1" <?php checked( ! empty( $b['show_csv'] ?? true ) ); ?>>
					Show CSV contact download button
				</label>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_booking_link">Booking Link</label></th>
			<td>
				<input type="url" id="gcm_booking_link" name="<?php echo esc_attr( $opt ); ?>[booking_link]" value="<?php echo esc_attr( $b['booking_link'] ?? '' ); ?>" class="regular-text" placeholder="https://...">
				<p class="description">Optional. External booking/scheduling URL (Vagaro, Square, Acuity, etc.). If set, a booking button appears on the Contact page.</p>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_booking_link_label">Booking Button Label</label></th>
			<td>
				<input type="text" id="gcm_booking_link_label" name="<?php echo esc_attr( $opt ); ?>[booking_link_label]" value="<?php echo esc_attr( $b['booking_link_label'] ?? 'Book Now' ); ?>" class="regular-text">
				<p class="description">Text displayed on the booking button. Default: Book Now</p>
			</td>
		</tr>
		<tr>
			<th><label for="gcm_booking_link_new_tab">Open in New Tab</label></th>
			<td>
				<label>
					<input type="checkbox" id="gcm_booking_link_new_tab" name="<?php echo esc_attr( $opt ); ?>[booking_link_new_tab]" value="1" <?php checked( ! empty( $b['booking_link_new_tab'] ) ); ?>>
					Open booking link in a new browser tab
				</label>
			</td>
		</tr>

	</table>

	<h2>Opening Hours</h2>
	<p class="description">Rows with no open/close time will be emitted as closed. Drag to reorder.</p>
	<div class="gcm-repeater" id="gcm-hours-repeater">
		<table class="gcm-repeater-table widefat striped">
			<thead>
				<tr>
					<th class="gcm-drag-handle-cell"></th>
					<th>Days</th>
					<th>Opens</th>
					<th>Closes</th>
					<th>Closed?</th>
					<th></th>
				</tr>
			</thead>
		<tbody class="gcm-repeater-body" id="gcm-hours-rows"
				data-sortable="true"
				data-name-base="<?php echo esc_attr( $opt ); ?>[hours]">
				<?php
				$days_all = [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ];
				foreach ( $hours as $ri => $row ) :
					$row_days = is_array( $row['days'] ) ? $row['days'] : [];
					?>
				<tr class="gcm-repeater-row">
					<td class="gcm-drag-handle-cell"><span class="gcm-drag-handle dashicons dashicons-move" title="Drag to reorder"></span></td>
					<td class="gcm-days-cell">
						<?php foreach ( $days_all as $d ) : ?>
							<label class="gcm-day-label">
								<input type="checkbox"
			name="<?php echo esc_attr( $opt ); ?>[hours][<?php echo absint( $ri ); ?>][days][]"
									value="<?php echo esc_attr( $d ); ?>"
									<?php checked( in_array( $d, $row_days, true ) ); ?>>
								<?php echo esc_html( substr( $d, 0, 3 ) ); ?>
							</label>
						<?php endforeach; ?>
					</td>
				<td><input type="time" name="<?php echo esc_attr( $opt ); ?>[hours][<?php echo absint( $ri ); ?>][open]" value="<?php echo esc_attr( $row['open'] ?? '' ); ?>" class="gcm-time-input"></td>
				<td><input type="time" name="<?php echo esc_attr( $opt ); ?>[hours][<?php echo absint( $ri ); ?>][close]" value="<?php echo esc_attr( $row['close'] ?? '' ); ?>" class="gcm-time-input"></td>
				<td style="text-align:center"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[hours][<?php echo absint( $ri ); ?>][closed]" value="1" <?php checked( ! empty( $row['closed'] ) ); ?>></td>
					<td><button type="button" class="button-link gcm-repeater-remove">&times;</button></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<button type="button" class="button gcm-repeater-add" data-target="gcm-hours-rows" data-template="hours">+ Add Row</button>
	</div>

	<h2>Service Areas</h2>
	<p class="description">Cities or regions you serve. Each becomes a <code>City</code> node in <code>areaServed</code>.</p>
	<div class="gcm-repeater" id="gcm-areas-repeater">
		<ul class="gcm-simple-list" id="gcm-areas-list" data-name-base="<?php echo esc_attr( $opt ); ?>[service_areas]">
			<?php foreach ( (array) ( $b['service_areas'] ?? [] ) as $ai => $area ) : ?>
				<li class="gcm-simple-list-item">
					<input type="text" name="<?php echo esc_attr( $opt ); ?>[service_areas][]"
						value="<?php echo esc_attr( $area ); ?>" class="regular-text" placeholder="City name">
					<button type="button" class="button-link gcm-repeater-remove">✕</button>
				</li>
			<?php endforeach; ?>
		</ul>
		<button type="button" class="button gcm-repeater-add" data-target="gcm-areas-list" data-template="area">+ Add Area</button>
	</div>

	<h2>Social Profiles (sameAs)</h2>
	<table class="form-table gcm-form-table">
		<?php
		$social_fields = [
			'facebook'  => 'Facebook',
			'instagram' => 'Instagram',
			'linkedin'  => 'LinkedIn',
			'youtube'   => 'YouTube',
			'twitter'   => 'Twitter / X',
			'bluesky'   => 'BlueSky',
			'pinterest' => 'Pinterest',
		];
		$accounts      = $b['accounts'] ?? [];
		foreach ( $social_fields as $field => $label ) :
			?>
		<tr>
			<th><label><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="url" name="<?php echo esc_attr( $opt ); ?>[accounts][<?php echo esc_attr( $field ); ?>]"
					value="<?php echo esc_attr( $accounts[ $field ] ?? '' ); ?>"
					class="large-text" placeholder="Full URL">
			</td>
		</tr>
		<?php endforeach; ?>
	</table>

</div>
