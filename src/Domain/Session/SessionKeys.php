<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session;

/**
 * Central registry for all Total CMS session keys.
 *
 * All session keys used by Total CMS are defined here as constants
 * to provide a single source of truth and prevent typos.
 *
 * Session keys use the 'totalcms.' namespace to avoid conflicts
 * with external application session data.
 */
final class SessionKeys
{
	// Authentication Keys
	public const string AUTH_USER             = 'totalcms.auth.user';
	public const string AUTH_COLLECTION       = 'totalcms.auth.collection';
	public const string AUTH_PERSISTENT_LOGIN = 'totalcms.auth.persistent_login';
	public const string IMPERSONATOR          = 'totalcms.auth.impersonator';

	/** The reset link this visitor followed (`token`, `collection`, `redirect`), for a custom reset page to show its form. */
	public const string PASSWORD_RESET        = 'totalcms.auth.password_reset';

	// Request Tracking Keys
	public const string REQUEST_ORIGIN_URL  = 'totalcms.requestOriginUrl';
	public const string REQUEST_REFERER_URL = 'totalcms.requestRefererUrl';

	// Activity Keys (login and download attempts are counted per IP on the
	// server by AuthThrottle, never in the session)
	public const string LAST_ACTIVITY = 'totalcms.lastActivity';
	public const string LOGIN_ORIGIN  = 'totalcms.loginOrigin';

	// Deferred work flags
	public const string LICENSE_CHECK_DUE = 'totalcms.licenseCheckDue';

	// WebAuthn Keys
	public const string WEBAUTHN_REGISTER_OPTIONS = 'totalcms.webauthn.register_options';
	public const string WEBAUTHN_AUTH_OPTIONS     = 'totalcms.webauthn.auth_options';

	// Commerce: the cart, as product ids and quantities. Never a price.
	public const string COMMERCE_CART = 'totalcms.commerce.cart';
	/** The customer (`collection/id`) whose stored cart this session's cart was last joined to. */
	public const string COMMERCE_CART_OWNER = 'totalcms.commerce.cartOwner';
	/** Set once a cart request has sent a price, so the log notes it once per session. */
	public const string COMMERCE_PRICE_NOTED = 'totalcms.commerce.priceNoted';

	/** The page of this site a checkout was started from, to bring the buyer back to if they give up. */
	public const string COMMERCE_CHECKOUT_FROM = 'totalcms.commerce.checkoutFrom';

	// Security Keys (Note: CSRF uses its own SESSION_KEY constant)
	// public const CSRF_TOKENS = '_csrf'; // Managed by CSRFTokenManager

	/**
	 * Check if a session key belongs to Total CMS.
	 *
	 * @param string $key Session key to check
	 *
	 * @return bool True if the key is managed by Total CMS
	 */
	public static function isTotalCMSKey(string $key): bool
	{
		return str_starts_with($key, 'totalcms.');
	}
}
