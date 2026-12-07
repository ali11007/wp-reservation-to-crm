<?php
/**
 * Declarative security policy defining required HTTP middleware checks per boundary.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Immutable security policy configuring HTTPS, origin, capability, context cookie/token, rate-limit, and CAPTCHA checks.
 */
final class SecurityPolicy {

	/**
	 * Whether active plugin lifecycle state is required.
	 *
	 * @var bool
	 */
	private bool $require_active_plugin;

	/**
	 * Whether HTTPS transport is required.
	 *
	 * @var bool
	 */
	private bool $require_https;

	/**
	 * Whether origin/referer validation should run.
	 *
	 * @var bool
	 */
	private bool $validate_origin;

	/**
	 * Whether an Origin or Referer header must be present (vs validate-when-present).
	 *
	 * @var bool
	 */
	private bool $require_origin_header;

	/**
	 * Whether WordPress manage_options capability is required.
	 *
	 * @var bool
	 */
	private bool $require_admin_capability;

	/**
	 * Whether an opaque SameSite context cookie is required.
	 *
	 * @var bool
	 */
	private bool $require_form_context;

	/**
	 * Whether a context-bound form token is required.
	 *
	 * @var bool
	 */
	private bool $require_form_token;

	/**
	 * Whether a single-use context-bound CAPTCHA verification is required.
	 *
	 * @var bool
	 */
	private bool $require_captcha;

	/**
	 * Optional rate-limit rule applied to the endpoint.
	 *
	 * @var RateLimitRule|null
	 */
	private ?RateLimitRule $rate_limit_rule;

	/**
	 * Constructor.
	 *
	 * @param bool               $require_active_plugin    Require active plugin lifecycle state.
	 * @param bool               $require_https            Require HTTPS transport.
	 * @param bool               $validate_origin          Validate Origin/Referer/Sec-Fetch-Site.
	 * @param bool               $require_origin_header    Require Origin or Referer presence.
	 * @param bool               $require_admin_capability Require manage_options capability.
	 * @param bool               $require_form_context     Require opaque SameSite context cookie.
	 * @param bool               $require_form_token       Require bound form token (implies form context).
	 * @param bool               $require_captcha          Require single-use CAPTCHA (implies form context).
	 * @param RateLimitRule|null $rate_limit_rule          Optional rate-limit rule.
	 */
	public function __construct(
		bool $require_active_plugin = true,
		bool $require_https = true,
		bool $validate_origin = true,
		bool $require_origin_header = true,
		bool $require_admin_capability = false,
		bool $require_form_context = false,
		bool $require_form_token = false,
		bool $require_captcha = false,
		?RateLimitRule $rate_limit_rule = null
	) {
		$this->require_active_plugin    = $require_active_plugin;
		$this->require_https            = $require_https;
		$this->validate_origin          = $validate_origin;
		$this->require_origin_header    = $require_origin_header;
		$this->require_admin_capability = $require_admin_capability;
		$this->require_form_context     = $require_form_context || $require_form_token || $require_captcha;
		$this->require_form_token       = $require_form_token;
		$this->require_captcha          = $require_captcha;
		$this->rate_limit_rule          = $rate_limit_rule;
	}

	/**
	 * Reusable policy preset for administrative read endpoints.
	 *
	 * @return self
	 */
	public static function admin_read(): self {
		return new self(
			true,
			true,
			true,
			false,
			true,
			false,
			false,
			false,
			null
		);
	}

	/**
	 * Reusable policy preset for administrative mutating endpoints.
	 *
	 * @return self
	 */
	public static function admin_mutation(): self {
		return new self(
			true,
			true,
			true,
			true,
			true,
			false,
			false,
			false,
			null
		);
	}

	/**
	 * Reusable policy preset for public read endpoints (services, doctors, slots).
	 *
	 * @param RateLimitRule|null $rate_limit_rule Optional rate-limit rule.
	 * @return self
	 */
	public static function public_read( ?RateLimitRule $rate_limit_rule = null ): self {
		return new self(
			true,
			true,
			true,
			false,
			false,
			false,
			false,
			false,
			$rate_limit_rule
		);
	}

	/**
	 * Reusable policy preset for public mutating endpoints bound to an opaque SameSite context cookie and form token.
	 *
	 * @param RateLimitRule|null $rate_limit_rule Optional rate-limit rule.
	 * @param bool               $require_captcha Whether single-use CAPTCHA verification is required.
	 * @return self
	 */
	public static function public_context_mutation(
		?RateLimitRule $rate_limit_rule = null,
		bool $require_captcha = false
	): self {
		return new self(
			true,
			true,
			true,
			true,
			false,
			true,
			true,
			$require_captcha,
			$rate_limit_rule
		);
	}

	/**
	 * Returns whether active plugin state is required.
	 *
	 * @return bool
	 */
	public function require_active_plugin(): bool {
		return $this->require_active_plugin;
	}

	/**
	 * Returns whether HTTPS is required.
	 *
	 * @return bool
	 */
	public function require_https(): bool {
		return $this->require_https;
	}

	/**
	 * Returns whether origin validation is enabled.
	 *
	 * @return bool
	 */
	public function validate_origin(): bool {
		return $this->validate_origin;
	}

	/**
	 * Returns whether Origin/Referer header presence is strictly required.
	 *
	 * @return bool
	 */
	public function require_origin_header(): bool {
		return $this->require_origin_header;
	}

	/**
	 * Returns whether manage_options capability is required.
	 *
	 * @return bool
	 */
	public function require_admin_capability(): bool {
		return $this->require_admin_capability;
	}

	/**
	 * Returns whether an opaque SameSite context cookie is required.
	 *
	 * @return bool
	 */
	public function require_form_context(): bool {
		return $this->require_form_context;
	}

	/**
	 * Returns whether a context-bound form token is required.
	 *
	 * @return bool
	 */
	public function require_form_token(): bool {
		return $this->require_form_token;
	}

	/**
	 * Returns whether single-use context-bound CAPTCHA verification is required.
	 *
	 * @return bool
	 */
	public function require_captcha(): bool {
		return $this->require_captcha;
	}

	/**
	 * Returns the optional rate-limit rule.
	 *
	 * @return RateLimitRule|null
	 */
	public function rate_limit_rule(): ?RateLimitRule {
		return $this->rate_limit_rule;
	}
}
