<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2026 51 Degrees Mobile Experts Limited, Davidson House,
 * Forbury Square, Reading, Berkshire, United Kingdom RG1 3EU.
 *
 * This Original Work is licensed under the European Union Public Licence
 * (EUPL) v.1.2 and is subject to its terms as set out below.
 *
 * If a copy of the EUPL was not distributed with this file, You can obtain
 * one at https://opensource.org/licenses/EUPL-1.2.
 *
 * The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 * amended by the European Commission) shall be deemed incompatible for
 * the purposes of the Work and the provisions of the compatibility
 * clause in Article 5 of the EUPL shall not apply.
 *
 * If using the Work as, or as part of, a network application, by
 * including the attribution notice(s) required under Article 5 of the EUPL
 * in the end user terms of the application under an appropriate heading,
 * such notice(s) shall fulfill the requirements of that article.
 * ********************************************************************* */

declare(strict_types=1);

namespace fiftyone\pipeline\agentsignature;

/**
 * The names, values and defaults of the agent signature element.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
final class Constants
{
    public const ELEMENT_DATA_KEY = 'agent-signature';

    // Evidence names, read under the header. prefix, or the query. prefix
    // where forwarded Evidence is trusted.
    public const SIGNATURE = 'signature';
    public const SIGNATURE_INPUT = 'signature-input';
    public const SIGNATURE_AGENT = 'signature-agent';
    public const HOST = 'host';
    public const PROTOCOL = 'protocol';
    public const REQUEST_METHOD = 'request-method';
    public const REQUEST_PATH = 'request-path';
    public const REQUEST_QUERY = 'request-query';

    // Property names, in lower case as PHP elements keep them.
    public const PROPERTY_STATUS = 'agentsignature';
    public const PROPERTY_REASON = 'agentsignaturereason';
    public const PROPERTY_AGENT = 'agentsignatureagent';
    public const PROPERTY_KEY_ID = 'agentsignaturekeyid';
    public const PROPERTY_ALGORITHM = 'agentsignaturealgorithm';
    public const PROPERTY_CREATED = 'agentsignaturecreated';
    public const PROPERTY_EXPIRES = 'agentsignatureexpires';
    public const PROPERTY_NONCE = 'agentsignaturenonce';
    public const PROPERTY_PURPOSE = 'agentsignaturepurpose';
    public const PROPERTY_NAME = 'agentsignaturename';
    public const PROPERTY_PRODUCT_TOKEN = 'agentsignatureproducttoken';
    public const PROPERTY_CARD_URL = 'agentsignaturecardurl';

    // Statuses.
    public const STATUS_ABSENT = 'Absent';
    public const STATUS_INVALID = 'Invalid';
    public const STATUS_UNVERIFIED = 'Unverified';
    public const STATUS_TIMEOUT = 'Timeout';
    public const STATUS_VERIFIED = 'Verified';

    // Reason codes.
    public const REASON_NO_SIGNATURE = 'NoSignature';
    public const REASON_FORWARDED_NOT_TRUSTED = 'ForwardedNotTrusted';
    public const REASON_MALFORMED = 'Malformed';
    public const REASON_TAG_MISMATCH = 'TagMismatch';
    public const REASON_MISSING_PARAMETER = 'MissingParameter';
    public const REASON_EXPIRED = 'Expired';
    public const REASON_NOT_YET_VALID = 'NotYetValid';
    public const REASON_NO_AGENT = 'NoAgent';
    public const REASON_INLINE_DIRECTORY = 'InlineDirectory';
    public const REASON_UNBOUND_SIGNATURE = 'UnboundSignature';
    public const REASON_COMPONENT_UNAVAILABLE = 'ComponentUnavailable';
    public const REASON_BASE_TOO_LARGE = 'BaseTooLarge';
    public const REASON_DIRECTORY_PENDING = 'DirectoryPending';
    public const REASON_DIRECTORY_UNAVAILABLE = 'DirectoryUnavailable';
    public const REASON_UNKNOWN_KEY = 'UnknownKey';
    public const REASON_KEY_EXPIRED = 'KeyExpired';
    public const REASON_UNSUPPORTED_ALGORITHM = 'UnsupportedAlgorithm';
    public const REASON_SIGNATURE_MISMATCH = 'SignatureMismatch';
    public const REASON_VERIFIED = 'Verified';

    // Protocol values.
    public const TAG_WEB_BOT_AUTH = 'web-bot-auth';
    public const TAG_DIRECTORY = 'http-message-signatures-directory';
    public const DEVICE_DATA_KEY = 'device';
    public const PROPERTY_IS_CRAWLER = 'IsCrawler';
    public const DIRECTORY_PATH = '/.well-known/http-message-signatures-directory';
    public const DIRECTORY_MEDIA_TYPE = 'application/http-message-signatures-directory+json';
    public const JSON_MEDIA_TYPE = 'application/json';
    public const AGENT_TYPE_DIRECTORY = 'directory';
    public const AGENT_TYPE_JWKS_URI = 'jwks_uri';
    public const AGENT_TYPE_CIMD = 'cimd';

    // Algorithm names from the RFC 9421 registry.
    public const ALGORITHM_ED25519 = 'ed25519';
    public const ALGORITHM_RSA_PSS_SHA512 = 'rsa-pss-sha512';
    public const ALGORITHM_ECDSA_P256_SHA256 = 'ecdsa-p256-sha256';
    public const ALGORITHM_HMAC_SHA256 = 'hmac-sha256';

    // Defaults. Periods are in milliseconds.
    public const DEFAULT_CACHE_SIZE = 1000;
    public const DEFAULT_CACHE_LIFETIME_MS = 24 * 60 * 60 * 1000;
    public const DEFAULT_NEGATIVE_CACHE_LIFETIME_MS = 5 * 60 * 1000;
    public const DEFAULT_WAIT_BUDGET_MS = 350;
    public const DEFAULT_FETCH_TIMEOUT_MS = 5000;
    public const DEFAULT_CLOCK_SKEW_MS = 60 * 1000;
    public const DEFAULT_MAX_LIFETIME_MS = 0;
    public const DEFAULT_ALLOW_LEGACY_SIGNATURE_AGENT = true;
    public const DEFAULT_ALLOW_INLINE_DIRECTORY = false;
    public const DEFAULT_TRUST_FORWARDED_EVIDENCE = false;
    public const DEFAULT_MAX_RESPONSE_BYTES = 256 * 1024;

    // The longest period a setting may name, one year in milliseconds.
    public const MAXIMUM_PERIOD_MS = 365 * 24 * 60 * 60 * 1000;

    // The most bytes a signature base may hold, 64 KB, counted before the
    // base is built.
    public const MAX_SIGNATURE_BASE_BYTES = 64 * 1024;

    // The fewest bits an RSA modulus may have for a signature to be checked
    // with it.
    public const MIN_RSA_MODULUS_BITS = 2048;

    // The most bits an RSA modulus may have for a signature to be checked
    // with it.
    public const MAX_RSA_MODULUS_BITS = 8192;

    // The most signatures tagged web-bot-auth that one request has checked,
    // as each can cost a wait for a key directory.
    public const MAX_SIGNATURES_CHECKED = 3;

    // The range of times, in Unix seconds, that created, expires, nbf and
    // exp may name, being the years 1 to 9999.
    public const MIN_UNIX_SECONDS = -62135596800;
    public const MAX_UNIX_SECONDS = 253402300799;

    // How long a registry and each agent card it lists are kept for, each
    // from the end of its own fetch.
    public const REGISTRY_LIFETIME_MINUTES = 60;

    // The most key directory fetches an element holds unfinished, each with
    // its connection open. A request that would start one more reports
    // Timeout.
    public const MAX_UNFINISHED_FETCHES = 20;

    // The most addresses, and the most key ids, an element writes a warning
    // for in WARNED_RESET_MINUTES. It writes the rest at debug level. A
    // supplied cache has this many places for the addresses.
    public const MAX_LOGGED_KEYS = 1000;

    // How long the addresses and the key ids warned of are kept, from the
    // first of each kind of warning. They are then forgotten, so each can
    // have a warning again. An element measures it with hrtime, which setting
    // the system clock does not change. A supplied cache is shared between
    // processes, so its places are measured with the system clock.
    public const WARNED_RESET_MINUTES = 60;

    // A key time above this is in milliseconds, not seconds.
    public const MILLISECOND_THRESHOLD = 100000000000;
}
