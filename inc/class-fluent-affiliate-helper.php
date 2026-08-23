<?php
/**
 * FluentAffiliate Helper — API compatibility layer.
 *
 * Provides a stable interface for interacting with FluentAffiliate across
 * plugin versions. Uses FluentAffiliate's Referral API when available and
 * retains the legacy Commission API as a fallback.
 *
 * Verified API surface (FluentAffiliate 1.x):
 *   - FluentAffiliate\App\Models\Affiliate — Eloquent-style model
 *   - FluentAffiliate\App\Models\Referral  — Eloquent-style model
 *   - FluentAffiliate\App\Modules\Integrations\BaseConnector
 *
 * @package WP_Ultimo_FluentAffiliate
 * @subpackage Helpers
 * @since 1.0.0
 */

namespace WP_Ultimo_FluentAffiliate;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * FluentAffiliate Helper Class.
 *
 * @since 1.0.0
 */
class FluentAffiliate_Helper {

	/**
	 * Check if FluentAffiliate is active and available.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_active() {

		return class_exists('FluentAffiliate\\App\\Models\\Affiliate')
			|| function_exists('fluentAffiliate')
			|| defined('FLUENT_AFFILIATE_PLUGIN_FILE')
			|| function_exists('fluentAffiliatePro');
	}

	/**
	 * Validate that an affiliate ID is active.
	 *
	 * @since 1.0.0
	 * @param int $affiliate_id Affiliate ID to validate.
	 * @return bool True if the affiliate exists and is active.
	 */
	public static function validate_affiliate($affiliate_id) {

		$affiliate_id = intval($affiliate_id);

		if ($affiliate_id <= 0) {
			return false;
		}

		if (class_exists('FluentAffiliate\\App\\Models\\Affiliate')) {
			try {
				$affiliate = \FluentAffiliate\App\Models\Affiliate::find($affiliate_id);
				return $affiliate && 'active' === $affiliate->status;
			} catch (\Exception $e) {
				self::log('Affiliate validation error: ' . $e->getMessage(), ['affiliate_id' => $affiliate_id]);
				return false;
			}
		}

		// Fallback: allow custom validation via filter.
		return (bool) apply_filters('wu_fluentaffiliate_validate_affiliate', true, $affiliate_id);
	}

	/**
	 * Get affiliate data by ID.
	 *
	 * @since 1.0.0
	 * @param int $affiliate_id Affiliate ID.
	 * @return array|false Affiliate data array or false if not found.
	 */
	public static function get_affiliate($affiliate_id) {

		$affiliate_id = intval($affiliate_id);

		if (! self::validate_affiliate($affiliate_id)) {
			return false;
		}

		if (class_exists('FluentAffiliate\\App\\Models\\Affiliate')) {
			try {
				$affiliate = \FluentAffiliate\App\Models\Affiliate::find($affiliate_id);

				if ($affiliate) {
					$user_details = $affiliate->user_details ?? [];
					$name         = $user_details['full_name'] ?? ($user_details['email'] ?? '');
					$email        = $user_details['email'] ?? ($affiliate->payment_email ?? '');

					$rate_details = method_exists($affiliate, 'getRateDetails') ? $affiliate->getRateDetails() : [];

					return [
						'id'              => $affiliate->id,
						'name'            => $name ?: $email,
						'email'           => $email,
						'status'          => $affiliate->status,
						'commission_rate' => $rate_details['rate'] ?? ($affiliate->commission_rate ?? 0),
					];
				}
			} catch (\Exception $e) {
				self::log('Get affiliate error: ' . $e->getMessage(), ['affiliate_id' => $affiliate_id]);
			}
		}

		return false;
	}

	/**
	 * Get all active affiliates for use in admin dropdowns.
	 *
	 * @since 1.0.0
	 * @return array Associative array of affiliate_id => display_name.
	 */
	public static function get_active_affiliates() {

		$affiliates = ['' => __('No affiliate assigned', 'ultimate-multisite-fluentaffiliate')];

		if (! self::is_active()) {
			return $affiliates;
		}

		if (class_exists('FluentAffiliate\\App\\Models\\Affiliate')) {
			try {
				$records = \FluentAffiliate\App\Models\Affiliate::where('status', 'active')->get();

				foreach ($records as $affiliate) {
					$user_details = $affiliate->user_details ?? [];
					$name         = $user_details['full_name'] ?? '';
					$email        = $user_details['email'] ?? ($affiliate->payment_email ?? '');
					$display      = $name ? sprintf('%s (%s)', $name, $email) : $email;

					$affiliates[ $affiliate->id ] = $display;
				}
			} catch (\Exception $e) {
				self::log('Failed to fetch affiliates for dropdown: ' . $e->getMessage());
			}
		}

		return apply_filters('wu_fluentaffiliate_available_affiliates', $affiliates);
	}

	/**
	 * Get a FluentAffiliate connector configured for Multisite Ultimate payments.
	 *
	 * @since 1.0.2
	 * @return object|false Connector instance or false when unavailable.
	 */
	private static function get_referral_connector() {

		if (! class_exists('FluentAffiliate\\App\\Modules\\Integrations\\BaseConnector')) {
			return false;
		}

		return new class() extends \FluentAffiliate\App\Modules\Integrations\BaseConnector {
			/**
			 * Configure the provider used for referral identity and native hooks.
			 */
			public function __construct() {
				$this->provider = 'wu_payment';
			}
		};
	}

	/**
	 * Create a commission record in FluentAffiliate.
	 *
	 * Uses FluentAffiliate's native Referral pipeline when available, including
	 * affiliate/default rates, customer and visit association, native filters,
	 * earnings recounts, and referral lifecycle actions. Older Commission APIs
	 * remain as fallbacks for compatibility.
	 *
	 * @since 1.0.0
	 * @param array $commission_data {
	 *     Commission data.
	 *
	 *     @type int    $affiliate_id   Required. FluentAffiliate affiliate ID.
	 *     @type float  $amount         Required. Order total used to calculate commission.
	 *     @type int    $reference_id   Required. WP Ultimo payment ID.
	 *     @type string $reference_type Required. Fixed as 'wu_payment'.
	 *     @type string $currency       Optional. Defaults to site currency.
	 *     @type string $description    Optional. Human-readable description.
	 *     @type string $customer_email Optional. Customer email.
	 *     @type string $customer_name  Optional. Customer display name.
	 *     @type int    $membership_id  Optional. Associated membership ID.
	 *     @type string $type           Optional. 'payment' or 'renewal'.
	 * }
	 * @return int|false Referral/commission ID on success, false on failure.
	 */
	public static function create_commission($commission_data) {

		// Validate required fields.
		$required = ['affiliate_id', 'amount', 'reference_id', 'reference_type'];
		foreach ($required as $field) {
			if (empty($commission_data[ $field ])) {
				self::log('Missing required commission field: ' . $field, $commission_data);
				return false;
			}
		}

		if (! self::validate_affiliate($commission_data['affiliate_id'])) {
			self::log('Invalid or inactive affiliate', ['affiliate_id' => $commission_data['affiliate_id']]);
			return false;
		}

		// Apply defaults.
		$commission_data = array_merge(
			[
				'status'      => 'unpaid',
				'currency'    => function_exists('wu_get_currency') ? wu_get_currency() : 'USD',
				'description' => '',
				'created_at'  => current_time('mysql'),
			],
			$commission_data
		);

		$commission_id = false;

		// FluentAffiliate 1.x uses referrals for commission records.
		if (
			class_exists('FluentAffiliate\\App\\Models\\Referral')
			&& class_exists('FluentAffiliate\\App\\Models\\Affiliate')
		) {
			try {
				$existing = self::get_commission_by_reference(
					$commission_data['reference_id'],
					$commission_data['reference_type']
				);

				if ($existing) {
					if ('renewal' === ($commission_data['type'] ?? '')) {
						$referral = \FluentAffiliate\App\Models\Referral::find($existing['id']);
						if ($referral && 'recurring_sale' !== $referral->type) {
							$referral->type = 'recurring_sale';
							$referral->save();
						}
					}

					return (int) $existing['id'];
				}

				$affiliate = \FluentAffiliate\App\Models\Affiliate::find($commission_data['affiliate_id']);
				$connector = self::get_referral_connector();

				if ($affiliate && $connector) {
					$order_total   = (float) $commission_data['amount'];
					$customer_name = trim((string) ($commission_data['customer_name'] ?? ''));
					$customer_data = [
						'email'      => sanitize_email($commission_data['customer_email'] ?? ''),
						'first_name' => $customer_name,
						'last_name'  => '',
					];
					$order_data    = [
						'referral_order_total' => $order_total,
						'currency'             => $commission_data['currency'],
						'items'                => [],
					];
					$referral_type = 'renewal' === ($commission_data['type'] ?? '') ? 'recurring_sale' : 'sale';

					if ($customer_data['email']) {
						$referral = $connector->createReferralForOrder(
							$affiliate,
							$customer_data,
							$order_data,
							[
								'provider_id' => $commission_data['reference_id'],
								'description' => $commission_data['description'],
								'status'      => $commission_data['status'],
								'type'        => $referral_type,
								'skip_visit'  => 'recurring_sale' === $referral_type,
							]
						);
					} else {
						$commission_amount = $affiliate->getCommission($order_total, 'sale');
						$commission_amount = apply_filters(
							'fluent_affiliate/commission',
							$commission_amount,
							[
								'affiliate'  => $affiliate,
								'order_data' => $order_data,
								'provider'   => 'wu_payment',
							]
						);

						$referral = $connector->recordReferral(
							[
								'affiliate_id' => $affiliate->id,
								'description'  => sanitize_text_field($commission_data['description']),
								'status'       => $commission_data['status'],
								'type'         => $referral_type,
								'amount'       => $commission_amount,
								'order_total'  => $order_total,
								'currency'     => $commission_data['currency'],
								'provider'     => 'wu_payment',
								'provider_id'  => $commission_data['reference_id'],
								'products'     => [],
							]
						);
					}

					if ($referral) {
						$referral->provider_sub_id = (string) ($commission_data['membership_id'] ?? '');
						$referral->settings        = [
							'customer_name'  => $customer_name,
							'customer_email' => $customer_data['email'],
							'payment_type'   => $commission_data['type'] ?? 'payment',
						];
						$referral->save();
						$commission_id = $referral->id;
					}
				}
			} catch (\Throwable $e) {
				self::log('Referral creation failed: ' . $e->getMessage());
			}
		}

		// Legacy method 1: Direct FluentAffiliate API function.
		if (! $commission_id && function_exists('fluentAffiliate') && method_exists(fluentAffiliate(), 'createCommission')) {
			try {
				$commission_id = fluentAffiliate()->createCommission($commission_data);
			} catch (\Exception $e) {
				self::log('fluentAffiliate()->createCommission() failed: ' . $e->getMessage());
			}
		}

		// Legacy method 2: CommissionService.
		if (! $commission_id && class_exists('FluentAffiliate\\App\\Services\\CommissionService')) {
			try {
				$service = new \FluentAffiliate\App\Services\CommissionService();
				if (method_exists($service, 'create')) {
					$commission_id = $service->create($commission_data);
				}
			} catch (\Exception $e) {
				self::log('CommissionService::create() failed: ' . $e->getMessage());
			}
		}

		// Legacy method 3: Direct model insertion.
		if (! $commission_id && class_exists('FluentAffiliate\\App\\Models\\Commission')) {
			try {
				$commission    = \FluentAffiliate\App\Models\Commission::create($commission_data);
				$commission_id = $commission->id ?? false;
			} catch (\Exception $e) {
				self::log('Commission::create() failed: ' . $e->getMessage());
			}
		}

		if ($commission_id) {
			self::log(
				'Commission created',
				[
					'commission_id' => $commission_id,
					'affiliate_id'  => $commission_data['affiliate_id'],
					'amount'        => $commission_data['amount'],
					'type'          => $commission_data['type'] ?? 'payment',
				]
			);

			/**
			 * Fires after a FluentAffiliate commission is successfully created.
			 *
			 * @since 1.0.0
			 * @param int   $commission_id   The new commission ID.
			 * @param array $commission_data The commission data used.
			 */
			do_action('wu_fluentaffiliate_commission_created', $commission_id, $commission_data);
		} else {
			self::log('All commission creation methods failed', $commission_data);
		}

		return $commission_id;
	}

	/**
	 * Get a commission by payment reference.
	 *
	 * @since 1.0.0
	 * @param int    $reference_id   Payment ID.
	 * @param string $reference_type Reference type (e.g. 'wu_payment').
	 * @return array|false Commission data array or false.
	 */
	public static function get_commission_by_reference($reference_id, $reference_type) {

		if (class_exists('FluentAffiliate\\App\\Models\\Referral')) {
			try {
				$referral = \FluentAffiliate\App\Models\Referral::where('provider', $reference_type)
					->where('provider_id', $reference_id)
					->first();

				if ($referral) {
					$data                   = $referral->toArray();
					$data['reference_id']   = $data['provider_id'];
					$data['reference_type'] = $data['provider'];
					return $data;
				}
			} catch (\Throwable $e) {
				self::log('get_commission_by_reference referral error: ' . $e->getMessage());
			}
		}

		if (class_exists('FluentAffiliate\\App\\Models\\Commission')) {
			try {
				$commission = \FluentAffiliate\App\Models\Commission::where('reference_id', $reference_id)
					->where('reference_type', $reference_type)
					->first();

				if ($commission) {
					return $commission->toArray();
				}
			} catch (\Exception $e) {
				self::log('get_commission_by_reference error: ' . $e->getMessage());
			}
		}

		return false;
	}

	/**
	 * Update a commission's status.
	 *
	 * @since 1.0.0
	 * @param int    $commission_id Commission ID.
	 * @param string $status        New status: pending|approved|paid|cancelled|refunded.
	 * @return bool True on success.
	 */
	public static function update_commission_status($commission_id, $status) {

		$commission_id = intval($commission_id);

		if ($commission_id <= 0) {
			return false;
		}

		$valid_statuses = ['pending', 'approved', 'paid', 'cancelled', 'refunded'];
		if (! in_array($status, $valid_statuses, true)) {
			return false;
		}

		$success = false;

		if (class_exists('FluentAffiliate\\App\\Models\\Referral')) {
			try {
				$referral  = \FluentAffiliate\App\Models\Referral::find($commission_id);
				$connector = self::get_referral_connector();

				if ($referral) {
					if (in_array($status, ['cancelled', 'refunded'], true) && $connector) {
						$connector->rejectReferral($referral);
						$success = 'rejected' === $referral->status;
					} elseif ('approved' === $status && $connector) {
						$connector->markReferralAsUnpaid($referral);
						$success = 'unpaid' === $referral->status;
					} else {
						$referral->status     = $status;
						$referral->updated_at = current_time('mysql');
						$success               = (bool) $referral->save();

						if ($success && $referral->affiliate) {
							$referral->affiliate->recountEarnings();
						}
					}
				}
			} catch (\Throwable $e) {
				self::log('Referral status update failed: ' . $e->getMessage());
			}
		}

		// Legacy method 1: Direct FluentAffiliate API.
		if (! $success && function_exists('fluentAffiliate') && method_exists(fluentAffiliate(), 'updateCommission')) {
			try {
				$success = (bool) fluentAffiliate()->updateCommission($commission_id, ['status' => $status]);
			} catch (\Exception $e) {
				self::log('fluentAffiliate()->updateCommission() failed: ' . $e->getMessage());
			}
		}

		// Method 2: Direct model update.
		if (! $success && class_exists('FluentAffiliate\\App\\Models\\Commission')) {
			try {
				$commission = \FluentAffiliate\App\Models\Commission::find($commission_id);
				if ($commission) {
					$commission->status     = $status;
					$commission->updated_at = current_time('mysql');
					$success                = (bool) $commission->save();
				}
			} catch (\Exception $e) {
				self::log('Commission::save() failed: ' . $e->getMessage());
			}
		}

		if ($success) {
			do_action('wu_fluentaffiliate_commission_status_updated', $commission_id, $status);
		}

		return $success;
	}

	/**
	 * Log a debug message.
	 *
	 * Only writes when WP_DEBUG is enabled. Also fires an action for custom loggers.
	 *
	 * @since 1.0.0
	 * @param string $message Log message.
	 * @param array  $context Optional context data.
	 * @return void
	 */
	public static function log($message, $context = []) {

		if (defined('WP_DEBUG') && WP_DEBUG) {
			$log_entry = '[FluentAffiliate Integration] ' . $message;

			if (! empty($context)) {
				$log_entry .= ' | Context: ' . wp_json_encode($context);
			}

			error_log($log_entry); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		do_action('wu_fluentaffiliate_log', $message, $context);
	}
}
