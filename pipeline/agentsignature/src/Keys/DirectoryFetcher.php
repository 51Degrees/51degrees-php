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

namespace fiftyone\pipeline\agentsignature\Keys;

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\LogText;
use fiftyone\pipeline\agentsignature\LogTexts;
use fiftyone\pipeline\agentsignature\Messages;
use fiftyone\pipeline\agentsignature\Parsing\SfItem;
use fiftyone\pipeline\agentsignature\Parsing\SignatureCandidate;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldParser;
use fiftyone\pipeline\agentsignature\Verification\SignatureBase;
use fiftyone\pipeline\agentsignature\Verification\SignatureVerifier;
use Psr\SimpleCache\CacheInterface;

/**
 * Fetches key directories, agent cards and registries, and checks what
 * comes back. Each fetch is a generator that a PendingFetch runs, which
 * yields a FetchRequest for each request and is sent its HttpResponse.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class DirectoryFetcher
{
    /**
     * The start of the key in the shared cache of each place for a document
     * that a request names
     */
    private const WARNED = 'agentsignature.warned';

    /** The same for the agent cards that registries name */
    public const WARNED_REGISTRY_CARDS = 'agentsignature.cards';

    /** A reason logged where a later request finishes a failed fetch */
    public const FAILED = 'the request failed';

    /** @var callable(): float */
    private $clock;

    /** @var callable(string, string): void */
    private $log;

    /** @var array<string, bool> The documents a warning was written for */
    private array $failuresLogged = [];

    /** When the first of those documents was added, from hrtime in nanoseconds */
    private int $failuresSince = 0;

    /** Holds the places of the documents warned of between requests */
    private ?CacheInterface $shared;

    /** The start of the key of each place in that cache */
    private string $warned;

    /** Makes the texts of the log entries */
    private LogTexts $texts;

    /** @var array<string> The registries whose read has not ended */
    private array $registriesLeft = [];

    /**
     * The registry whose cards are being read, how many it lists, and how
     * many of them have not been read
     *
     * @var null|array{string, int, int}
     */
    private ?array $cardsOf = null;

    /**
     * @param callable(): float $clock the time in seconds, for the places in
     *   the shared cache
     * @param callable(string, string): void $log logs a message at a level
     * @param string $warned the start of the key of each place in the shared
     *   cache, as each fetcher has places of its own
     * @param null|LogTexts $texts makes the texts of the log entries, or null
     *   where no request names what is fetched, as with a registry
     */
    public function __construct(callable $clock, callable $log, ?CacheInterface $shared = null, string $warned = self::WARNED, ?LogTexts $texts = null)
    {
        $this->clock = $clock;
        $this->log = $log;
        $this->shared = $shared;
        $this->warned = $warned;
        $this->texts = $texts ?? new LogTexts();
    }

    /**
     * What makes the texts of the log entries.
     *
     * @internal
     */
    public function texts(): LogTexts
    {
        return $this->texts;
    }

    /**
     * The text a log entry gives for a fetch, or the package's own text where
     * a later request carried the fetch on.
     *
     * @internal
     *
     * @param int $started the request that started the fetch
     * @param string $known what is logged then
     */
    public function answered(string $text, int $started, string $known): string
    {
        return $started === $this->texts->request() ? $this->texts->text($text)->loggable() : $known;
    }

    /**
     * Fetches the keys for an address of a type.
     *
     * @param null|LogText $logged the address for the log, where it is made
     * @return \Generator<int, FetchRequest, HttpResponse, DirectoryEntry>
     */
    public function fetch(string $url, string $type, ?LogText $logged = null): \Generator
    {
        $started = $this->texts->request();
        $logged = $logged ?? $this->texts->text($url);
        if (!AddressCheck::isSafe($url)) {
            return $this->failed($url, $type, CurlHttpClient::REFUSED_ADDRESS, false, $logged);
        }
        if ($type === Constants::AGENT_TYPE_CIMD) {
            $failure = '';
            $card = yield from $this->readCard($url, $failure, $started, $logged);
            if ($card === null) {
                return $this->failed($url, $type, $failure, $failure !== CurlHttpClient::REFUSED_ADDRESS, $logged);
            }
            if ($card->jwks !== null) {
                return DirectoryEntry::succeeded($card->jwks, $card, DirectoryEntry::now(), null);
            }
            if ($card->jwksUri === null || $card->jwksUri === '') {
                return $this->failed($url, $type, 'the agent card names no keys', true, $logged);
            }
            if (!AddressCheck::isSafe($card->jwksUri)) {
                return $this->failed($url, $type, 'the agent card names an address that may not be fetched', false, $logged);
            }

            // The address of the keys for the log entries.
            $keys = $this->texts->text(
                $started === $this->texts->request() ? $card->jwksUri : 'the address its agent card names'
            );

            return yield from $this->fetchDirectory($card->jwksUri, Constants::AGENT_TYPE_JWKS_URI, $card, $started, $keys);
        }

        return yield from $this->fetchDirectory($url, $type, null, $started, $logged);
    }

    /**
     * Reads a key set carried inline.
     */
    public function readInline(string $url, string $content): DirectoryEntry
    {
        $directory = KeyDirectory::fromJson($content);
        if ($directory === null) {
            return $this->failed($url, Constants::AGENT_TYPE_DIRECTORY, 'the directory could not be read', false);
        }
        $this->reportMillisecondTimes($this->texts->text($url), $directory);

        return DirectoryEntry::succeeded($directory, null, DirectoryEntry::now(), null);
    }

    /**
     * Fetches an agent card, giving null where it cannot be read.
     *
     * @return \Generator<int, FetchRequest, HttpResponse, ?AgentCard>
     */
    public function fetchCard(string $url): \Generator
    {
        $failure = '';
        $logged = $this->texts->text($url);
        $card = yield from $this->readCard($url, $failure, $this->texts->request(), $logged);
        if ($card === null) {
            $this->logFailure(Messages::LOG_CARD_FETCH_FAILED, $url, Constants::AGENT_TYPE_CIMD, $failure, $failure !== CurlHttpClient::REFUSED_ADDRESS, $logged);
        }

        return $card;
    }

    /**
     * Fetches an agent card, giving null and setting why where it cannot be
     * read.
     *
     * @return \Generator<int, FetchRequest, HttpResponse, ?AgentCard>
     */
    private function readCard(string $url, string &$failure, int $started, LogText $logged): \Generator
    {
        if (!AddressCheck::isSafe($url)) {
            $failure = CurlHttpClient::REFUSED_ADDRESS;

            return null;
        }
        $response = yield new FetchRequest($url, Constants::JSON_MEDIA_TYPE, Constants::AGENT_TYPE_CIMD, $logged);
        $responseFailure = $this->responseFailure($response, $url, 'the card', $started);
        if ($responseFailure !== null) {
            $failure = $responseFailure;

            return null;
        }
        $card = AgentCard::parse((string) $response->body, $url);
        if ($card === null) {
            $failure = 'the card could not be read';
        }

        return $card;
    }

    /**
     * Fetches each registry and every card it lists, as the cards by the
     * address of their keys. The read of a registry ends with one warning
     * that gives how many of its cards could not be read, if any.
     *
     * @param array<string> $registries
     * @return \Generator<int, FetchRequest, HttpResponse, array<string, AgentCard>>
     */
    public function fetchCards(array $registries): \Generator
    {
        $cards = [];
        $this->registriesLeft = $registries;
        foreach ($registries as $registry) {
            $response = yield new FetchRequest($registry, 'text/plain');
            $failure = $this->responseFailure($response, $registry, 'the registry', $this->texts->request(), false);
            array_shift($this->registriesLeft);
            if ($failure !== null) {
                // The operator gave this address, so it always has a warning.
                ($this->log)('warning', sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, $registry, $failure));
                continue;
            }
            $listed = self::parseRegistry((string) $response->body);
            $notRead = count($listed);
            $this->cardsOf = [$registry, count($listed), $notRead];
            foreach ($listed as $cardUrl) {
                $card = yield from $this->fetchCard($cardUrl);
                if ($card === null) {
                    continue;
                }
                $this->cardsOf = [$registry, count($listed), --$notRead];
                if ($card->jwksUri !== null && $card->jwksUri !== '') {
                    $cards[$card->jwksUri] = $card;
                }
            }
            $this->logCardsNotRead();
        }

        return $cards;
    }

    /**
     * Logs what a read of the registries that ended early left unread, which
     * is the card it was on, how many cards of that registry could not be
     * read, and each registry it had not read.
     *
     * @param bool $tried whether the request it was on was tried
     */
    public function cardsFailed(string $reason, ?FetchRequest $request, bool $tried): void
    {
        $reason = Messages::loggable($reason);
        if ($tried && $request !== null && $request->type === Constants::AGENT_TYPE_CIMD) {
            $this->logFailure(Messages::LOG_CARD_FETCH_FAILED, $request->url, Constants::AGENT_TYPE_CIMD, $reason, true, $request->logged ?? $this->texts->text($request->url));
        }
        $this->logCardsNotRead();
        foreach ($this->registriesLeft as $registry) {
            $reached = $tried && $request !== null && $request->url === $registry;
            ($this->log)('warning', sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, $registry, $reached ? $reason : 'the fetch timeout ran out before it was read'));
        }
    }

    /**
     * Logs how many cards of the registry being read could not be read, if
     * any, which ends its read.
     */
    private function logCardsNotRead(): void
    {
        [$registry, $listed, $notRead] = $this->cardsOf ?? ['', 0, 0];
        $this->cardsOf = null;
        if ($notRead > 0) {
            ($this->log)('warning', sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, $notRead, $listed, $registry));
        }
    }

    /**
     * The card addresses a registry lists, one to a line, where a # starts
     * a comment. A line whose address may not be fetched is dropped.
     *
     * @return array<string>
     */
    public static function parseRegistry(string $text): array
    {
        $result = [];
        foreach (explode("\n", $text) as $line) {
            $comment = strpos($line, '#');
            if ($comment !== false) {
                $line = substr($line, 0, $comment);
            }
            $line = trim($line);
            if ($line !== '' && AddressCheck::isSafe($line)) {
                $result[] = $line;
            }
        }

        return $result;
    }

    /**
     * @return \Generator<int, FetchRequest, HttpResponse, DirectoryEntry>
     */
    private function fetchDirectory(string $url, string $type, ?AgentCard $card, int $started, LogText $logged): \Generator
    {
        $response = yield new FetchRequest($url, Constants::DIRECTORY_MEDIA_TYPE, $type, $logged);
        $failure = $this->responseFailure($response, $url, 'the document', $started, false);
        if ($failure !== null) {
            return $this->failed($url, $type, $failure, $failure !== CurlHttpClient::REFUSED_ADDRESS, $logged);
        }
        if (self::wasRedirected($response, $url)) {
            return $this->failed($url, $type, 'the request was redirected', true, $logged);
        }
        $mediaType = $response->mediaType();
        if (!self::isAcceptableMediaType($mediaType, $type)) {
            return $this->failed($url, $type, $mediaType === null
                ? "the media type was 'absent'"
                : sprintf("the media type was '%s'", $this->answered($mediaType, $started, 'one the element does not read')), true, $logged);
        }
        $body = (string) $response->body;
        $directory = KeyDirectory::fromJson($body);
        if ($directory === null) {
            return $this->failed($url, $type, 'the directory could not be read', true, $logged);
        }
        $this->reportMillisecondTimes($logged, $directory);
        $signatureFailure = self::responseSignatureFailure($url, $response, $body, $directory);
        if ($signatureFailure !== null) {
            return $this->failed($url, $type, $signatureFailure, true, $logged);
        }

        $entry = DirectoryEntry::succeeded($directory, $card, DirectoryEntry::now(), $response->maxAge());
        $entry->directoryJson = $body;

        return $entry;
    }

    /**
     * Why a response cannot be used, or null where it can.
     *
     * @param int $started the request that started the fetch
     */
    private function responseFailure(HttpResponse $response, string $url, string $what, int $started, bool $checkRedirect = true): ?string
    {
        if ($response->error !== null) {
            return self::isFixedError($response->error)
                ? Messages::loggable($response->error)
                : $this->answered($response->error, $started, self::FAILED);
        }
        if ($response->status !== 200) {
            return sprintf('the response status was %d', $response->status);
        }
        if ($checkRedirect && self::wasRedirected($response, $url)) {
            return 'the request was redirected';
        }
        if ($response->body === null) {
            return $what . ' was too long to read';
        }

        return null;
    }

    /**
     * Whether an error is a fixed text of this package or of curl.
     */
    private static function isFixedError(string $error): bool
    {
        if ($error === CurlHttpClient::REFUSED_ADDRESS) {
            return true;
        }
        for ($code = 1; $code < 100 && function_exists('curl_strerror'); ++$code) {
            if (curl_strerror($code) === $error) {
                return true;
            }
        }

        return false;
    }

    private static function wasRedirected(HttpResponse $response, string $url): bool
    {
        return $response->url !== '' && self::normalize($response->url) !== self::normalize($url);
    }

    private static function normalize(string $url): string
    {
        $parts = AddressCheck::parse($url);
        if ($parts === null) {
            return $url;
        }
        $path = (string) ($parts['path'] ?? '');

        return AddressCheck::origin($parts) . ($path === '' ? '/' : $path) .
            (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private static function isAcceptableMediaType(?string $mediaType, string $type): bool
    {
        return $mediaType === Constants::DIRECTORY_MEDIA_TYPE ||
            ($type === Constants::AGENT_TYPE_JWKS_URI && $mediaType === Constants::JSON_MEDIA_TYPE);
    }

    /**
     * Checks a directory response's content digest, and the signature it
     * carries under the directory tag with the key in the body it names.
     * Gives why it fails, or null. A readable sha-256 digest is checked
     * whenever the header is there. The signature is checked where a
     * Signature-Input that can be read has an Inner List member under the
     * directory tag, so a response with no Signature-Input, one that cannot
     * be read, or one signed only under another tag is accepted. Under the
     * directory tag, a Signature header or member that cannot be read is a
     * signature that cannot be checked, so the response fails.
     */
    private static function responseSignatureFailure(string $url, HttpResponse $response, string $body, KeyDirectory $directory): ?string
    {
        $digest = $response->header('content-digest');
        if ($digest !== null && self::digestDiffers($digest, $body)) {
            return 'the content digest did not match the body';
        }
        $inputHeader = $response->header('signature-input');
        $input = $inputHeader === null ? null : StructuredFieldParser::parseDictionary($inputHeader);
        if ($input === null) {
            return null;
        }
        $label = null;
        foreach ($input as $name => $member) {
            // The directory tag is a String, so a tag written as a Token is
            // another tag.
            if ($member->isInnerList && ($member->parameters['tag'] ?? null) === Constants::TAG_DIRECTORY) {
                $label = (string) $name;
                break;
            }
        }
        if ($label === null) {
            return null;
        }
        $signatureHeader = $response->header('signature');
        $signature = $signatureHeader === null ? null : StructuredFieldParser::parseDictionary($signatureHeader);
        $candidate = SignatureCandidate::pair($label, $input[$label], $signature[$label] ?? null);
        if ($candidate === null) {
            return 'the response signature could not be read';
        }
        $parts = AddressCheck::parse($url);
        $authority = $parts === null
            ? null
            : SignatureBase::authority(
                (string) $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
                strtolower((string) $parts['scheme'])
            );
        $resolve = static function (string $name, SfItem $component) use ($authority, $response): ?string {
            // The strict, byte sequence and trailer forms, and a named
            // member of a dictionary header, need the value written again,
            // which the element does not do, for a header or for the
            // authority.
            foreach (['sf', 'bs', 'tr', 'key'] as $flag) {
                if ($component->hasParameter($flag)) {
                    return null;
                }
            }
            if ($name === '@authority') {
                return $component->hasParameter('req') ? $authority : null;
            }
            if ($name !== '' && $name[0] === '@') {
                return null;
            }
            if ($component->hasParameter('req')) {
                return null;
            }
            $value = $response->header($name);

            return $value === null ? null : trim($value, SignatureBase::WHITESPACE);
        };
        $base = null;
        $built = SignatureBase::build($candidate->coveredComponents, $candidate->signatureParams, $resolve, $base);
        if ($built === SignatureBase::TOO_LARGE) {
            return 'the signature base of the response is too long';
        }
        if ($built !== SignatureBase::BUILT) {
            return 'a covered component of the response signature could not be rebuilt';
        }
        $key = $directory->findKey($candidate->keyId);
        if ($key === null) {
            return 'the response signature named a key the directory does not hold';
        }
        [$algorithm, $supported] = SignatureVerifier::resolveAlgorithm($key, $candidate->algorithm);
        if (!$supported || !SignatureVerifier::verify($algorithm, $key, (string) $base, $candidate->signature)) {
            return 'the response signature did not check out';
        }

        return null;
    }

    /**
     * Whether the sha-256 member of a Content-Digest header differs from the
     * body's. A header or a sha-256 member that cannot be read is not
     * evidence against the response.
     */
    private static function digestDiffers(string $header, string $body): bool
    {
        $dictionary = StructuredFieldParser::parseDictionary($header);
        $member = $dictionary === null ? null : ($dictionary['sha-256'] ?? null);
        $expected = $member === null ? null : $member->bytes();
        if ($expected === null) {
            return false;
        }

        return !hash_equals($expected, hash('sha256', $body, true));
    }

    /**
     * Logs that the keys could not be had and gives the entry that says so.
     *
     * @param bool $tried whether a fetch was tried, which it is not where
     *   the element refuses the address, the keys came in the header or no
     *   time was left for it
     * @param null|LogText $logged the address for the log, where it is made
     */
    public function failed(string $url, string $type, string $reason, bool $tried = true, ?LogText $logged = null): DirectoryEntry
    {
        $this->logFailure(Messages::LOG_DIRECTORY_FETCH_FAILED, $url, $type, $reason, $tried, $logged ?? $this->texts->text($url));

        return DirectoryEntry::failed(DirectoryEntry::now(), $reason);
    }

    /**
     * Writes one warning for each address and type it is fetched as that
     * cannot be read, up to MAX_LOGGED_KEYS of them until they are
     * forgotten, and any other failure at debug level, as is an address no
     * fetch was tried for, which does not count towards the limit. Text in
     * the reason that a response carried is already written by
     * Messages::loggable.
     */
    private function logFailure(string $message, string $url, string $type, string $reason, bool $tried, LogText $logged): void
    {
        $level = $tried && $this->isFirstFailure(self::documentKey($type, $url)) ? 'warning' : 'debug';
        ($this->log)($level, sprintf($message, $logged->loggable(), $reason));
    }

    /**
     * The key of a document in the cache, and among those warned of, which
     * is the type its address is fetched as and then the address.
     */
    public static function documentKey(string $type, string $url): string
    {
        return $type . ' ' . $url;
    }

    /**
     * Whether a document is to have a warning, which is then remembered. The
     * element keeps the documents it warned of, up to MAX_LOGGED_KEYS, and
     * forgets them WARNED_RESET_MINUTES after the first of them. A shared
     * cache, where there is one, has to have the document's place empty too.
     */
    private function isFirstFailure(string $key): bool
    {
        // A hash holds the key in few bytes, however long it is.
        $document = substr(hash('sha256', $key), 0, 40);
        $elapsed = hrtime(true);
        if ($this->failuresLogged === [] || $elapsed - $this->failuresSince >= Constants::WARNED_RESET_MINUTES * 60 * 1000000000) {
            $this->failuresLogged = [];
            $this->failuresSince = $elapsed;
        }
        if (count($this->failuresLogged) >= Constants::MAX_LOGGED_KEYS || isset($this->failuresLogged[$document])) {
            return false;
        }
        if ($this->shared !== null && !$this->takePlace($this->shared, $document)) {
            return false;
        }
        $this->failuresLogged[$document] = true;

        return true;
    }

    /**
     * Takes a document's place in the shared cache, giving false where it is
     * taken. There are MAX_LOGGED_KEYS places and the hash of the document
     * chooses one, so there is no count for requests that run together to
     * overwrite. Two documents can share a place, and the second then has no
     * warning. Requests that find a place empty at the same moment each write
     * a mark of their own, and one that reads back the mark of another has
     * lost the place. A place is empty again after WARNED_RESET_MINUTES. The
     * time in it says so for a cache that keeps an entry longer. A cache that
     * fails, or gives back anything but a mark, leaves the element's own
     * limit to decide.
     */
    private function takePlace(CacheInterface $shared, string $document): bool
    {
        $place = $this->warned . '.' . hexdec(substr($document, 0, 7)) % Constants::MAX_LOGGED_KEYS;
        $period = Constants::WARNED_RESET_MINUTES * 60;
        $now = (int) ($this->clock)();
        try {
            if (self::isMark($shared->get($place), $now, $period)) {
                return false;
            }
            $mark = $now . ' ' . bin2hex(random_bytes(8));
            $shared->set($place, $mark, $period);
            $held = $shared->get($place);

            return $held === $mark || !self::isMark($held, $now, $period);
        } catch (\Throwable $e) {
            // The element's own limit still holds.
            return true;
        }
    }

    /**
     * Whether what the shared cache holds in a place is a mark written in
     * the period, which is the time and then what sets it apart.
     *
     * @param mixed $value
     */
    private static function isMark($value, int $now, int $period): bool
    {
        if (!is_string($value) || preg_match('~^(\d{1,15}) [0-9a-f]{16}$~D', $value, $match) !== 1) {
            return false;
        }
        $age = $now - (int) $match[1];

        return $age >= 0 && $age < $period;
    }

    private function reportMillisecondTimes(LogText $logged, KeyDirectory $directory): void
    {
        if ($directory->timesWereInMilliseconds) {
            ($this->log)('debug', sprintf(Messages::LOG_MILLISECOND_KEY_TIMES, $logged->loggable()));
        }
    }
}
