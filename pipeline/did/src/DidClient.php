<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2027 51 Degrees Mobile Experts Limited, Davidson House,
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

namespace fiftyone\pipeline\did;

use ArgumentCountError;
use Closure;
use Composer\InstalledVersions;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SwanCommunity\Owid\Version;
use Throwable;

/**
 * Client for every manipulation of a 51Did a server needs against the
 * 51Degrees cloud, so server code never hand-writes HTTP or key handling.
 *
 * 1. Fetches the signing public keys, holds them, and picks the key in
 *    force when a given 51Did was created ({@see DidClient::publicKeys()}
 *    and {@see DidClient::publicKeyFor()}).
 * 2. Verifies a 51Did's signature offline against that key
 *    ({@see DidClient::verifySignature()}).
 * 3. Verifies a 51Did's signature through the cloud's verify endpoint
 *    ({@see DidClient::verify()}), or does so and also reads the Human
 *    Confidence Value the 51Did carries ({@see DidClient::verifyDetailed()}).
 * 4. Redeems a sealed creator context result on the server, with the
 *    License Key, and returns a typed {@see RedeemResult}
 *    ({@see DidClient::redeem()}).
 *
 * Creating a 51Did is not part of this client. Creation is the cloud `json`
 * endpoint, and a page creates from the browser because the identifier
 * describes the browser's own connection. The verify-context and
 * verify-full endpoints are browser calls for the same reason.
 *
 * Credentials never appear in a URL. The key list and verify calls are
 * GETs with the resource key in the route (`id/key/{resource}` and
 * `id/verify/{resource}`). Redeem is a POST to `id/redeem` whose form body
 * carries the resource key beside the License Key, because a query string
 * is written to access logs and the cloud's POST route takes the resource
 * key from the form rather than the path.
 *
 * The cloud publishes a key only once its period has started or is about
 * to, and each entry carries `endsAt`, the next key's start. The client
 * verifies offline until a 51Did is dated within the boundary tolerance
 * of the newest entry's end, or of its start where the cloud sent no end,
 * and then fetches the entries from the newest start held, at most once
 * a minute. A key may be replaced before its `endsAt`, and the client
 * picks up the replacement on the first signature that fails with the
 * keys held, or at the next daily fetch of the whole list.
 *
 * The key list cache is per instance. PHP runs one request per process
 * state, so under a long-running application server the cache lives for
 * the life of the instance, while under the built-in `php -S` server each
 * request starts afresh and fetches the keys again.
 */
final class DidClient
{
    /** The cloud API base used when no endpoint is given or set. */
    public const DEFAULT_ENDPOINT = 'https://cloud.51degrees.com/api/v4/';

    /**
     * The environment variable read for the API base when the constructor
     * argument is absent, the same one the cloud request engine honours.
     */
    public const CLOUD_ENDPOINT_VARIABLE = '_51DEGREES_CLOUD_ENDPOINT';

    /**
     * The environment variable read for the API base when
     * {@see DidClient::CLOUD_ENDPOINT_VARIABLE} is not set or is empty.
     *
     * @deprecated use {@see DidClient::CLOUD_ENDPOINT_VARIABLE}
     */
    public const ENDPOINT_VARIABLE = 'FOD_CLOUD_API_URL';

    /** The Composer package name, sent in the User-Agent. */
    public const PACKAGE_NAME = '51degrees/fiftyone.pipeline.did';

    /**
     * How old the key list may be before the whole list is fetched again.
     * This bounds how long a key replaced before its scheduled end can
     * still be trusted offline.
     */
    public const KEY_LIST_MAX_AGE_SECONDS = 24 * 60 * 60;

    private const BOUNDARY_TOLERANCE_SECONDS = 15 * 60;

    /**
     * The shortest gap between fetches made because the keys held end too
     * soon for a date, or because a signature failed with them, so that a
     * date nothing is published for yet, or a forged one, cannot make
     * every lookup call the cloud.
     */
    private const REFETCH_INTERVAL_SECONDS = 60;

    /**
     * The longest encoded identifier the client sends. This is a guard
     * against obviously malformed input rather than the size of a 51Did,
     * so that a hostile value is refused before it is decoded, before a
     * key is fetched and before the cloud is called. The figure is
     * arbitrary and generous on purpose, and says nothing about how long
     * an identifier is.
     */
    private const MAXIMUM_ENCODED_LENGTH = 4096;

    /**
     * Written to the PHP error log when the API base came from the
     * deprecated environment variable, which is named first, then the
     * one that replaces it.
     */
    private const OLD_ENDPOINT_VARIABLE_MESSAGE =
        'The cloud endpoint was read from the environment variable %s, '
        . 'which is deprecated. %s replaces it, so set that to the same '
        . 'value.';

    /**
     * Whether the deprecated variable has been reported since PHP started
     * the script, which under a web server is since the request began.
     */
    private static bool $oldEndpointVariableReported = false;

    private string $resourceKey;
    private ?string $licenseKey;
    private string $endpoint;

    /**
     * The transport, and the hiding of the license key, sealed result and
     * transaction, which {@see HumanConfidenceClient} shares.
     */
    private CloudCaller $cloud;
    private Closure $clock;

    /** @var PublicKey[]|null The keys held, oldest start first. */
    private ?array $keys = null;

    /** When the whole list was last fetched, which sets its age. */
    private int $keysFetchedAt = 0;

    /** When a fetch limited to once a minute last started, or null. */
    private ?int $refetchedAt = null;

    /**
     * @param string $resourceKey The page's resource key, public by nature.
     * @param string|null $licenseKey The account's License Key, server side
     *     only, needed to redeem where the account holds License Keys.
     * @param string|null $endpoint The API base including `/api/v4/`. When
     *     null the `_51DEGREES_CLOUD_ENDPOINT` environment variable is read,
     *     then the deprecated `FOD_CLOUD_API_URL`, then
     *     {@see DidClient::DEFAULT_ENDPOINT}. A value with or without a
     *     trailing slash is normalised to end in exactly one.
     * @param callable|null $transport An HTTP transport for tests, called as
     *     `$transport(string $method, string $url, string[] $headers,
     *     string $body): array{status: int, body: string}` and throwing a
     *     {@see RuntimeException} on a transport failure. The default uses
     *     `file_get_contents` with a stream context.
     * @param callable|null $clock A clock for tests returning the current
     *     Unix timestamp. The default is `time()`.
     * @param string|null $licenceKey Deprecated: use `$licenseKey`. The
     *     earlier name of the License Key, still accepted as a named
     *     argument with an `E_USER_DEPRECATED` warning.
     *
     * @throws InvalidArgumentException when the resource key is empty, or
     *     when a License Key is given as both `licenseKey` and `licenceKey`.
     */
    public function __construct(
        string $resourceKey,
        ?string $licenseKey = null,
        ?string $endpoint = null,
        ?callable $transport = null,
        ?callable $clock = null,
        ?string $licenceKey = null
    ) {
        if (trim($resourceKey) === '') {
            throw new InvalidArgumentException(
                'A resource key is required.'
            );
        }
        if (
            $licenseKey !== null && $licenseKey !== '' &&
            $licenceKey !== null && $licenceKey !== ''
        ) {
            throw new InvalidArgumentException(
                'Give the License Key as licenseKey only.'
            );
        }
        if ($licenceKey !== null && $licenceKey !== '') {
            trigger_error(
                'The licenceKey parameter of DidClient::__construct() is '
                . 'obsolete. Use licenseKey.',
                E_USER_DEPRECATED
            );
        }
        $licenseKey = ($licenseKey === null || $licenseKey === '')
            ? $licenceKey
            : $licenseKey;
        $this->resourceKey = $resourceKey;
        $this->licenseKey = ($licenseKey === null || $licenseKey === '')
            ? null
            : $licenseKey;
        $this->endpoint = CloudCaller::endpointFrom(
            ($endpoint === null || $endpoint === '')
                ? self::endpointFromEnvironment()
                : $endpoint
        );
        $this->cloud = new CloudCaller(
            $this->endpoint,
            $this->licenseKey,
            $transport,
            [$this->resourceKey]
        );
        $this->clock = $clock === null
            ? static fn (): int => time()
            : Closure::fromCallable($clock);
    }

    /**
     * The API base from the environment, or null when neither variable
     * holds a value. The deprecated variable is read only when the new
     * one gives nothing. Its use is written to the PHP error log, because
     * the package has no logger, once for each time PHP runs the script.
     * Under a web server that is once in each request that builds a
     * client from the deprecated variable.
     */
    private static function endpointFromEnvironment(): ?string
    {
        $new = getenv(self::CLOUD_ENDPOINT_VARIABLE);
        if ($new !== false && $new !== '') {
            return $new;
        }
        $old = getenv(self::ENDPOINT_VARIABLE);
        if ($old === false || $old === '') {
            return null;
        }
        if (!self::$oldEndpointVariableReported) {
            self::$oldEndpointVariableReported = true;
            error_log(sprintf(
                self::OLD_ENDPOINT_VARIABLE_MESSAGE,
                self::ENDPOINT_VARIABLE,
                self::CLOUD_ENDPOINT_VARIABLE
            ));
        }

        return $old;
    }

    /** The API base, ending in one slash. */
    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    /** The resource key the client was built with. */
    public function getResourceKey(): string
    {
        return $this->resourceKey;
    }

    /**
     * Whether the client was given a License Key. A License Key is
     * needed only by {@see DidClient::redeem()}, so a client without
     * one still reads keys and verifies signatures.
     */
    public function hasLicenseKey(): bool
    {
        return $this->licenseKey !== null;
    }

    /**
     * Whether the client was given a License Key.
     *
     * @deprecated Use {@see DidClient::hasLicenseKey()}.
     */
    public function hasLicenceKey(): bool
    {
        trigger_error(
            'DidClient::hasLicenceKey() is obsolete. Use hasLicenseKey().',
            E_USER_DEPRECATED
        );
        return $this->hasLicenseKey();
    }

    /**
     * The signing public keys held, oldest start first, fetched on first
     * use and then answered from the cache. The cloud publishes a key only
     * once its period has started or is about to, so the newest entry is
     * normally the key in force. Each later fetch is merged in without
     * dropping older entries, because 51Dids made long ago verify against
     * them.
     *
     * @return PublicKey[]
     *
     * @throws CloudException when the key endpoint answers other than 200.
     * @throws RuntimeException when the cloud cannot be reached, the answer
     *     is not a key list, or any entry in the list is malformed.
     */
    public function publicKeys(): array
    {
        if ($this->keys === null) {
            $this->fetchKeys(null);
        }
        return $this->keys;
    }

    /**
     * The key in force when the identifier was created, being the entry
     * whose start is latest on or before the identifier's date, or null when
     * there is no such entry or that entry had ended by then.
     *
     * The whole list is fetched again before answering when it is more
     * than a day old. The entries from the newest start held are fetched
     * first, at most once a minute, when the date is within the boundary
     * tolerance of the end of the keys held, being the newest entry's end
     * or, where the cloud sent none, its start. Otherwise the answer comes
     * from the keys held.
     *
     * @throws CloudException when the key endpoint answers other than 200.
     * @throws RuntimeException when the cloud cannot be reached.
     */
    public function publicKeyFor(FodId $fodId): ?PublicKey
    {
        $at = $fodId->getDate();
        $this->fetchFor($at);
        return self::inForceAt($this->keys, $at);
    }

    /**
     * Verifies the identifier's signature offline against the published
     * keys, mirroring the check the cloud's verify endpoint makes.
     *
     * 1. The envelope version must be 3.
     * 2. The payload must be at least the base length for its type, being
     *    the 5 header bytes plus a 32 byte match key, or 16 for a Random
     *    identifier. Anything beyond the base is a creator context section
     *    and is accepted, since the signature covers the whole payload.
     * 3. The candidate keys are the entry in force at the identifier's
     *    date, plus the neighbouring entry either side of a nearby key
     *    boundary where those differ. They are tried in that order and
     *    the first that verifies answers true.
     *    Every earlier key is never tried, because one leaked key from any
     *    past period could then sign identifiers dated today.
     * 4. When none verifies, this call fetched nothing, and a key held
     *    starts on or before the date, the entries from the newest such
     *    key's start are fetched, at most once a minute, and the
     *    candidates tried once more, because that key may have been
     *    replaced before its scheduled end.
     * 5. No candidate, meaning no key held was in force within the
     *    boundary tolerance of the date, answers false.
     *    {@see DidClient::verifySignatureDetailed()} says which of the
     *    five cases it was, and {@see DidClient::publicKeyFor()}
     *    returning null says the same for this one case.
     *
     * @throws CloudException when the key endpoint answers other than 200.
     * @throws RuntimeException when the cloud cannot be reached.
     * @throws \SwanCommunity\Owid\OwidException when a published key is not
     *     a valid public key.
     */
    public function verifySignature(FodId $fodId): bool
    {
        return $this->verifySignatureDetailed($fodId)
            === SignatureCheck::Verified;
    }

    /**
     * The same check as {@see DidClient::verifySignature()}, answering
     * which of the five things happened rather than only whether the
     * identifier is genuine.
     *
     * Only {@see SignatureCheck::Verified} says the signature was
     * examined against a key and matched, and only
     * {@see SignatureCheck::Invalid} says it was examined and did not.
     * The other three say the check never happened, because the
     * envelope version is not one this package issues, or the payload
     * is too short to hold a complete identifier, or the published
     * schedule covers no key for the identifier's date. A caller that
     * treats those three as forged reports its own outage as an
     * attack, which is why they are told apart here.
     *
     * The outcome names are the same in every 51Did package, so they
     * can be logged or carried between services.
     *
     * @throws CloudException when the key endpoint answers other than 200.
     * @throws RuntimeException when the cloud cannot be reached.
     * @throws \SwanCommunity\Owid\OwidException when a published key is
     *     not a valid public key.
     */
    public function verifySignatureDetailed(FodId $fodId): SignatureCheck
    {
        if ($fodId->getVersion() !== Version::Version3) {
            return SignatureCheck::UnsupportedVersion;
        }
        $payload = $fodId->getPayload();
        if (strlen($payload) < FodIdLayout::HEADER_LENGTH) {
            return SignatureCheck::InvalidLength;
        }
        $isRandom = IdType::fromFlags(ord($payload[FodIdLayout::FLAGS_OFFSET]))
            === IdType::Random;
        $baseLength = FodIdLayout::HEADER_LENGTH + ($isRandom
            ? FodIdLayout::GUID_LENGTH
            : FodIdLayout::MATCH_KEY_LENGTH);
        if (strlen($payload) < $baseLength) {
            return SignatureCheck::InvalidLength;
        }
        $at = $fodId->getDate();
        $fetched = $this->fetchFor($at);
        $check = self::checkWith($this->keys, $fodId, $at);
        if ($check === SignatureCheck::Invalid && !$fetched) {
            // The key held for the date may have been replaced before its
            // scheduled end, and the entries from its start carry the
            // replacement. A list fetched for this call cannot be better.
            $held = self::newestStartedBy($this->keys, $at);
            if ($held !== null && $this->refetch($held->startsAt)) {
                $check = self::checkWith($this->keys, $fodId, $at);
            }
        }
        return $check;
    }

    /**
     * Verifies the identifier's signature through the cloud's verify
     * endpoint, which needs no License Key and counts as one use. A string
     * is read first with {@see FodId::tryFromBase64()} and refused when it
     * is not a 51Did, so a malformed value costs no use, and is otherwise
     * sent as given, in either base64 alphabet. A {@see FodId} is sent in
     * the URL-safe form. The identifier goes under both parameter names,
     * `51did` and `owid`, so the request works with hosts that read either
     * one. Hosts that recognise both prefer `51did` and keep `owid` as a
     * compatibility alias.
     *
     * @return bool True for `{ "valid": true }` with a 200, false for
     *     `{ "valid": false }` and for any 400 that holds `valid`, whatever
     *     it says.
     *
     * @throws InvalidArgumentException when a string value is far longer
     *     than any identifier or is not a 51Did, either of which is refused
     *     before the request with the message naming which, or when the
     *     cloud answered 400, carrying the cloud's message.
     * @throws CloudException for any other status.
     * @throws RuntimeException when the cloud cannot be reached.
     */
    public function verify(FodId|string $fodId): bool
    {
        return $this->verifyRequest($fodId, false)->valid;
    }

    /**
     * The same call as {@see DidClient::verify()}, answering with the
     * Human Confidence Value the 51Did carries as well as whether it is
     * valid. The cloud sends the Value for a 51Did whose signature
     * verifies, and only to a call that presents a License Key valid for
     * Human Confidence. So where the client holds a License Key, this call
     * presents it in the `X-51D-License-Key` header, never in the URL.
     * {@see DidClient::verify()} sends no License Key, as before. Where the
     * cloud sends no Value,
     * {@see VerifyResponse::$humanConfidenceNullReason} says why.
     *
     * @throws InvalidArgumentException when a string value is far longer
     *     than any identifier or is not a 51Did, either of which is refused
     *     before the request with the message naming which, or when the
     *     cloud answered 400 without `valid`, carrying the cloud's message.
     * @throws CloudException for any other status.
     * @throws RuntimeException when the cloud cannot be reached.
     */
    public function verifyDetailed(FodId|string $fodId): VerifyResponse
    {
        return $this->verifyRequest($fodId, true);
    }

    /**
     * The verify call, presenting the License Key in a header where asked
     * to and the client holds one.
     */
    private function verifyRequest(
        FodId|string $fodId,
        bool $presentLicense
    ): VerifyResponse {
        $value = self::wireForm($fodId);
        $headers = [];
        if ($presentLicense && $this->licenseKey !== null) {
            $headers[] = 'X-51D-License-Key: ' . $this->licenseKey;
        }
        $response = $this->request(
            'GET',
            'id/verify/' . rawurlencode($this->resourceKey),
            ['51did' => $value, 'owid' => $value],
            null,
            $headers
        );
        $status = $response['status'];
        $json = json_decode($response['body'], true);
        if (is_array($json) && array_key_exists('valid', $json)
            && ($status === 200 || $status === 400)
        ) {
            return VerifyResponse::fromResponse(
                $status,
                $this->cloud->withoutLicenseKey($response['body'])
            );
        }
        if ($status === 400) {
            throw new InvalidArgumentException(
                $this->errorsText($json, $response['body'])
            );
        }
        throw new CloudException(
            $status,
            $this->hide($response['body']),
            "The verify endpoint answered {$status}: "
            . $this->excerpt($response['body'])
        );
    }

    /**
     * Redeems a sealed creator context result against the identifier, on
     * the server, with the License Key. Sends `POST {endpoint}id/redeem`
     * with a form body of `resource`, `51did`, `sealedResult`, `result`,
     * `transaction`, `challenge` and `license` (omitted when the client
     * holds no License Key). Counts as one use, the second of the two a
     * browser-based context check costs.
     *
     * The sealed result goes as both `sealedResult` and `result`, and the
     * transaction as both `transaction` and `challenge`, with the same
     * values, so the call works with a service that reads only the older
     * names. A service that reads both takes the current names and adds an
     * `obsolete` array to its answer, which the client ignores.
     *
     * A call that passes the arguments by position works as before. The
     * parameters `result` and `challenge` are the obsolete names of
     * `sealedResult` and `transaction`. They still work when passed by
     * name, raise an `E_USER_DEPRECATED` naming the replacement, and give
     * way to the current name when both are passed. For the sealed result,
     * an empty value counts as not passed, under either name, so an empty
     * `sealedResult` takes the obsolete one's value. A transaction that is
     * given, including an empty one, is sent exactly as given, and
     * `challenge` is used only where `transaction` is not given or is
     * null, as
     * https://github.com/51Degrees/specifications/blob/main/did-specification/package-surface.md#a-sealed-creator-context-result
     * requires.
     *
     * @param FodId|string $fodId The identifier the server knows
     *     independently, as a {@see FodId} or a string in either alphabet.
     * @param string|null $sealedResult The sealed result exactly as the
     *     verify-context or verify-full endpoint returned it to the browser,
     *     as `sealedResult` or, from a service that predates that name, as
     *     `result`. Required, under this name or the obsolete one.
     * @param string|null $transaction The single-use transaction value
     *     given to the verify endpoint, or an empty string where none was.
     *     Null, the default, means not given, and is sent as empty unless
     *     the obsolete `challenge` is passed.
     * @param string|null $result Obsolete. Use `sealedResult`.
     * @param string|null $challenge Obsolete. Use `transaction`.
     *
     * @return RedeemResult For a 200, and for a 503 where the status is
     *     {@see RedeemStatus::Unconfirmed} and the caller may retry.
     *
     * @throws ArgumentCountError when no sealed result is passed under
     *     either name, as PHP throws for a missing argument.
     * @throws InvalidArgumentException when a string value is far longer
     *     than any identifier or is not a 51Did, either of which is refused
     *     before the request with the message naming which, or when the
     *     cloud answered 400, carrying the cloud's message.
     * @throws NotSupportedException when the remote server does not offer
     *     the creator context (404), with a message naming the redeem URL.
     * @throws CloudException for any other status.
     * @throws RuntimeException when the cloud cannot be reached.
     */
    public function redeem(
        FodId|string $fodId,
        ?string $sealedResult = null,
        ?string $transaction = null,
        ?string $result = null,
        ?string $challenge = null
    ): RedeemResult {
        if ($result !== null) {
            trigger_error(
                'The result parameter of DidClient::redeem() is obsolete. '
                . 'Use sealedResult.',
                E_USER_DEPRECATED
            );
            $sealedResult = self::currentOrObsolete($sealedResult, $result);
        }
        if ($challenge !== null) {
            trigger_error(
                'The challenge parameter of DidClient::redeem() is obsolete. '
                . 'Use transaction.',
                E_USER_DEPRECATED
            );
            // A given transaction is sent exactly as given, even when
            // empty, so the obsolete name is used only where none was.
            $transaction ??= $challenge;
        }
        $transaction ??= '';
        if ($sealedResult === null) {
            throw new ArgumentCountError(
                'DidClient::redeem() needs a sealed result, passed as '
                . 'sealedResult.'
            );
        }
        $form = [
            'resource' => $this->resourceKey,
            '51did' => self::wireForm($fodId),
            'sealedResult' => $sealedResult,
            'result' => $sealedResult,
            'transaction' => $transaction,
            'challenge' => $transaction,
        ];
        if ($this->licenseKey !== null) {
            $form['license'] = $this->licenseKey;
        }
        // Every value given for the sealed result or the transaction, under
        // either name, is hidden in what this call throws.
        return $this->cloud->redeem(
            'id/redeem',
            $form,
            [$sealedResult, $transaction, $result, $challenge],
            'the creator context',
            RedeemResult::fromResponse(...)
        );
    }

    /**
     * Picks between a current name and its obsolete one. An empty value
     * counts as not sent, so the obsolete value is used only where the
     * current one is null or empty, and the current one wins when both
     * are non-empty.
     */
    private static function currentOrObsolete(
        ?string $current,
        ?string $obsolete
    ): ?string {
        return ($current === null || $current === '') && $obsolete !== null
            ? $obsolete
            : $current;
    }

    /**
     * Fetches first where the keys held cannot answer for the moment, and
     * says whether it did. The whole list is fetched when none is held yet
     * or it is more than a day old. At most once a minute, the entries from
     * the newest start held are fetched when the moment is within the
     * boundary tolerance of the end of the keys held, and the whole list is
     * fetched when the last answer held no keys at all. Otherwise no
     * request is made.
     */
    private function fetchFor(DateTimeImmutable $at): bool
    {
        if ($this->keys === null
            || ($this->clock)() - $this->keysFetchedAt
                > self::KEY_LIST_MAX_AGE_SECONDS
        ) {
            $this->fetchKeys(null);
            return true;
        }
        $end = self::heldUntil($this->keys);
        if ($end === null
            || $at->getTimestamp() + self::BOUNDARY_TOLERANCE_SECONDS >= $end
        ) {
            return $this->refetch(self::newest($this->keys)?->startsAt);
        }
        return false;
    }

    /**
     * Fetches the entries from the start given, or the whole list where
     * there is none, unless a fetch made here started less than a minute
     * ago, and says whether it fetched. The time is recorded before the
     * request, so a failed fetch holds the next one back too.
     */
    private function refetch(?DateTimeImmutable $since): bool
    {
        $now = ($this->clock)();
        if ($this->refetchedAt !== null) {
            $elapsed = $now - $this->refetchedAt;
            // A clock set back is no reason to stop fetching, so only a
            // recent fetch in the past holds the next one back.
            if ($elapsed >= 0 && $elapsed < self::REFETCH_INTERVAL_SECONDS) {
                return false;
            }
        }
        $this->refetchedAt = $now;
        $this->fetchKeys($since);
        return true;
    }

    /**
     * Fetches the key list from `GET {endpoint}id/key/{resource}` and merges
     * it into the keys held. A start given goes as `datetime`, so the answer
     * holds the entry with that start and any later ones. Without one the
     * whole list is fetched, which also resets the list's age. Each entry's
     * start is `startsAt`, or the compatibility field `created` when
     * `startsAt` is absent, and its end is `endsAt` where present.
     * `weekStart` is ignored.
     *
     * @throws CloudException when the endpoint answers other than 200.
     * @throws RuntimeException when the answer is not a JSON array or any
     *     entry is malformed.
     */
    private function fetchKeys(?DateTimeImmutable $since): void
    {
        $query = [];
        if ($since !== null) {
            $query['datetime'] = gmdate(
                'Y-m-d\TH:i:s\Z',
                $since->getTimestamp()
            );
        }
        $response = $this->request(
            'GET',
            'id/key/' . rawurlencode($this->resourceKey),
            $query
        );
        if ($response['status'] !== 200) {
            throw new CloudException(
                $response['status'],
                $this->hide($response['body']),
                "The key endpoint answered {$response['status']}: "
                . $this->excerpt($response['body'])
            );
        }
        try {
            $json = json_decode(
                $this->cloud->withoutLicenseKey($response['body']),
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The key endpoint did not answer with a key list: '
                . $this->excerpt($response['body']),
                0,
                $exception
            );
        }
        if (!is_array($json)) {
            throw new RuntimeException(
                'The key endpoint did not answer with a key list: '
                . $this->excerpt($response['body'])
            );
        }
        $keys = [];
        foreach ($json as $index => $entry) {
            if (!is_object($entry)) {
                throw new RuntimeException(
                    "Key list entry {$index} is not an object."
                );
            }
            $start = $entry->startsAt ?? $entry->created ?? null;
            if (!is_string($start)) {
                throw new RuntimeException(
                    "Key list entry {$index} has no string startsAt or "
                    . 'created.'
                );
            }
            $pem = $entry->publicKey ?? null;
            if (!is_string($pem)) {
                throw new RuntimeException(
                    "Key list entry {$index} has no string publicKey."
                );
            }
            $startsAt = self::parseMoment($start);
            if ($startsAt === null) {
                throw new RuntimeException(
                    "Key list entry {$index} has an invalid start: "
                    . $this->hide($start)
                );
            }
            $end = $entry->endsAt ?? null;
            $endsAt = null;
            if ($end !== null) {
                if (!is_string($end)) {
                    throw new RuntimeException(
                        "Key list entry {$index} has an endsAt that is not "
                        . 'a string.'
                    );
                }
                $endsAt = self::parseMoment($end);
                if ($endsAt === null) {
                    throw new RuntimeException(
                        "Key list entry {$index} has an invalid endsAt: "
                        . $this->hide($end)
                    );
                }
                if ($endsAt <= $startsAt) {
                    throw new RuntimeException(
                        "Key list entry {$index} does not end after it "
                        . 'starts.'
                    );
                }
            }
            $keys[] = new PublicKey($startsAt, $pem, $endsAt);
        }
        $this->keys = self::merge($this->keys ?? [], $keys);
        if ($since === null) {
            $this->keysFetchedAt = ($this->clock)();
        }
    }

    /**
     * The keys held with an answer merged in by start, oldest first. An
     * entry in the answer replaces the held entry with the same start,
     * because a later answer may carry an end the earlier one did not, or
     * an end moved earlier where the key was replaced. Held entries the
     * answer leaves out are kept, because 51Dids made long ago verify
     * against them.
     *
     * @param PublicKey[] $held
     * @param PublicKey[] $answer
     * @return PublicKey[]
     */
    private static function merge(array $held, array $answer): array
    {
        $byStart = [];
        foreach (array_merge($held, $answer) as $key) {
            $byStart[$key->startsAt->getTimestamp()] = $key;
        }
        ksort($byStart);
        return array_values($byStart);
    }

    /**
     * Reads a key's start or end from the ISO 8601 form the cloud writes,
     * being a date, a `T`, a time with optional fractional seconds, and
     * then `Z` or a numeric offset. Anything else is refused, because the
     * date constructor turns an empty string, a space, `now` and other
     * loose words into the current time, which would put a key that never
     * existed at the head of the schedule.
     *
     * @return DateTimeImmutable|null Null when the value is not that form.
     */
    private static function parseMoment(string $value): ?DateTimeImmutable
    {
        $iso = '/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(\\.\\d+)?'
            . '(Z|[+-]\\d{2}:?\\d{2})$/';
        if (preg_match($iso, $value) !== 1) {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The entry in force at the moment, being the newest whose start has
     * passed, or null when the moment precedes every entry or that entry
     * had ended by then.
     *
     * @param PublicKey[] $keys
     */
    private static function inForceAt(
        array $keys,
        DateTimeImmutable $at
    ): ?PublicKey {
        $best = self::newestStartedBy($keys, $at);
        if ($best !== null && $best->endsAt !== null
            && $best->endsAt->getTimestamp() <= $at->getTimestamp()
        ) {
            return null;
        }
        return $best;
    }

    /**
     * The newest entry whose start is on or before the moment, whether or
     * not it has ended, or null when the moment precedes every entry.
     *
     * @param PublicKey[] $keys
     */
    private static function newestStartedBy(
        array $keys,
        DateTimeImmutable $at
    ): ?PublicKey {
        $moment = $at->getTimestamp();
        $best = null;
        foreach ($keys as $key) {
            $start = $key->startsAt->getTimestamp();
            if ($start > $moment) {
                continue;
            }
            if ($best === null || $start > $best->startsAt->getTimestamp()) {
                $best = $key;
            }
        }
        return $best;
    }

    /**
     * The entries that may have signed something created at the moment,
     * best first. The entry in force, then the neighbouring entry either
     * side of a nearby key boundary, each added only where it differs
     * from those already chosen.
     *
     * @param PublicKey[] $keys
     * @return PublicKey[]
     */
    private static function candidatesFor(
        array $keys,
        DateTimeImmutable $at
    ): array {
        if ($keys === []) {
            return [];
        }
        $moment = $at->getTimestamp();
        $tolerance = self::BOUNDARY_TOLERANCE_SECONDS;
        $candidates = [];
        foreach ([
            self::inForceAt($keys, $at),
            self::inForceAt($keys, $at->setTimestamp($moment - $tolerance)),
            self::inForceAt($keys, $at->setTimestamp($moment + $tolerance)),
        ] as $candidate) {
            if ($candidate !== null
                && !in_array($candidate, $candidates, true)
            ) {
                $candidates[] = $candidate;
            }
        }
        return $candidates;
    }

    /**
     * The outcome of trying the candidate keys for the moment from the
     * list given.
     *
     * @param PublicKey[] $keys
     */
    private static function checkWith(
        array $keys,
        FodId $fodId,
        DateTimeImmutable $at
    ): SignatureCheck {
        $candidates = self::candidatesFor($keys, $at);
        if ($candidates === []) {
            return SignatureCheck::NoKeyForDate;
        }
        foreach ($candidates as $key) {
            if ($fodId->verify($key->pem)) {
                return SignatureCheck::Verified;
            }
        }
        return SignatureCheck::Invalid;
    }

    /**
     * @param PublicKey[] $keys
     * @return PublicKey|null The entry with the latest start, or null.
     */
    private static function newest(array $keys): ?PublicKey
    {
        $newest = null;
        foreach ($keys as $key) {
            if ($newest === null
                || $key->startsAt->getTimestamp()
                    > $newest->startsAt->getTimestamp()
            ) {
                $newest = $key;
            }
        }
        return $newest;
    }

    /**
     * Where the keys held stop, as a Unix timestamp, being the newest
     * entry's end, or its start where the cloud sent no end. Null when no
     * keys are held.
     *
     * @param PublicKey[] $keys
     */
    private static function heldUntil(array $keys): ?int
    {
        $newest = self::newest($keys);
        if ($newest === null) {
            return null;
        }
        return ($newest->endsAt ?? $newest->startsAt)->getTimestamp();
    }

    /**
     * The identifier as sent on the wire. A {@see FodId} goes in the
     * URL-safe form, which needs no encoding, and has already been read so
     * there is nothing to check. A string is checked here and sent as
     * given, in whichever alphabet it arrived, so the cloud sees exactly
     * what the caller was handed.
     *
     * Two things are refused before any key fetch or call, in this order.
     * A value longer than {@see DidClient::MAXIMUM_ENCODED_LENGTH} is
     * refused before it is even read, because the figure is client policy
     * for obviously hostile input and not a property of the format. Then a
     * string that {@see FodId::tryFromBase64()} does not read as a 51Did is
     * refused with the status named, and the payload version where that is
     * the reason, so a malformed value costs no use and the caller learns
     * the specific reason rather than a generic one.
     */
    private static function wireForm(FodId|string $fodId): string
    {
        $value = $fodId instanceof FodId ? $fodId->asBase64Url() : $fodId;
        if (strlen($value) > self::MAXIMUM_ENCODED_LENGTH) {
            throw new InvalidArgumentException(
                'The value is far longer than any identifier, so it was '
                . 'refused without calling the cloud.'
            );
        }
        if (is_string($fodId)) {
            $read = FodId::tryFromBase64($fodId);
            if (!$read->ok) {
                $version = $read->payloadVersion === null
                    ? ''
                    : ', payload version ' . $read->payloadVersion;
                throw new InvalidArgumentException(
                    'The value is not a 51Did (' . $read->status->value
                    . $version . '), so it was refused without calling the cloud.'
                );
            }
        }
        return $value;
    }

    /**
     * Sends one request to the cloud through the shared transport. A
     * redirect is not followed, and an answer from 300 to 399 is thrown as
     * a {@see CloudException} whose message names the endpoint, with no
     * resource key, and the status.
     *
     * @param array<string, string> $query
     * @param array<string, string>|null $form A form body to POST, or null.
     * @param string[] $extraHeaders Headers to add to the defaults.
     * @return array{status: int, body: string}
     *
     * @throws CloudException when the cloud answers with a redirect.
     * @throws RuntimeException when the transport fails or answers in the
     *     wrong shape.
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $form = null,
        array $extraHeaders = []
    ): array {
        return $this->cloud->request(
            $method,
            $path,
            $query,
            $form,
            $extraHeaders
        );
    }

    /**
     * Leaves the keys out of what var_dump() and print_r() show.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['endpoint' => $this->endpoint];
    }

    /**
     * The cloud's `errors` text from a 400 body, or the body itself where
     * there is none, with the license key hidden.
     *
     * @param mixed $json
     */
    private function errorsText($json, string $body): string
    {
        return $this->cloud->errorsText($json, $body);
    }

    /**
     * The text with the license key, if one was given, replaced whole, as
     * {@see CloudCaller::hide()} replaces it.
     */
    private function hide(string $text): string
    {
        return $this->cloud->hide($text);
    }

    /**
     * The start of a body for a message, with the license key hidden.
     */
    private function excerpt(string $body): string
    {
        return $this->cloud->excerpt($body);
    }
}
