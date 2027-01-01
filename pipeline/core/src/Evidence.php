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

namespace fiftyone\pipeline\core;

/**
 * Storage of evidence on a FlowData object.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/evidence.md
 */
class Evidence
{
    /**
     * PHP's own default for max_input_vars, used where the setting cannot
     * be read. See maxInputVars().
     */
    private const DEFAULT_MAX_INPUT_VARS = 1000;

    /**
     * The two request headers PHP puts in $_SERVER without the HTTP_ prefix,
     * by their $_SERVER name, with the header name each is given in the web
     * request.
     */
    private const UNPREFIXED_HEADERS = [
        'CONTENT_TYPE' => 'content-type',
        'CONTENT_LENGTH' => 'content-length',
    ];

    protected FlowData $flowData;

    /**
     * @var array<string, int|string>
     */
    protected array $evidence = [];

    /**
     * The key each value is held under, in $evidence or $unaccepted, by
     * that key in lower case. Evidence keys ignore letter case, so a key set
     * again in other letters replaces the value and keeps the letters it
     * was first set with, in whichever collection it is held.
     *
     * @var array<string, string>
     */
    private array $keys = [];

    /**
     * Values no element in the Pipeline accepts and the Pipeline does not
     * keep, held apart from the values above so that only a reader asking
     * for them sees them. A Cloud Request Engine sends them, because what
     * the cloud service uses changes over time. Every other reader, being an
     * element's filtered view, the JavaScript served to the browser and the
     * client side cache key, reads the accepted values alone.
     *
     * @var array<string, int|string>
     */
    protected array $unaccepted = [];

    /**
     * The keys in $evidence that no element accepts, which the Pipeline
     * keeps for an element to read, see Pipeline::keepsEvidenceKey().
     *
     * @var array<string, bool>
     */
    private array $kept = [];

    /**
     * The key the web request is held under.
     */
    public const HTTP_REQUEST_KEY = 'server.http-request';

    /**
     * The key the scheme of the connection is held under, being http or
     * https.
     */
    public const REQUEST_SCHEME_KEY = 'server.request-scheme';

    /**
     * Server values that say there is a request. With none of them and no
     * header, there is no connection. An address, a port, or HTTPS alone
     * does not say there is a request.
     */
    private const REQUEST_VALUES = [
        'REQUEST_METHOD', 'REQUEST_URI', 'SERVER_PROTOCOL', 'GATEWAY_INTERFACE',
    ];

    /**
     * The keys the request line is held under, being the method, the path
     * and the query string without its ?, each exactly as it was sent.
     */
    public const REQUEST_METHOD_KEY = 'server.request-method';
    public const REQUEST_PATH_KEY = 'server.request-path';
    public const REQUEST_QUERY_KEY = 'server.request-query';

    /**
     * The web request, kept apart from the values above so that it never
     * reaches an element's filter, a cache key or a request to the cloud.
     */
    protected ?HttpRequest $httpRequest = null;

    /**
     * Evidence container constructor.
     *
     * @param \fiftyone\pipeline\core\FlowData $flowData Parent FlowData
     */
    public function __construct(FlowData $flowData)
    {
        $this->flowData = $flowData;
    }

    /**
     * Add the key value pair to the evidence collection where a flow
     * element accepts the key or the Pipeline keeps it, and to the
     * unaccepted collection otherwise, so that a Cloud Request Engine can
     * still send it. A key is held in one collection or the other and never
     * in both.
     *
     * @param int|string $value
     */
    public function set(string $key, $value): void
    {
        $this->flowData->checkNotFinished('evidence');

        $accepted = $this->flowData->pipeline->getEvidenceKeyFilter()
            ->filterEvidenceKey($key);

        $lower = strtolower($key);
        if (isset($this->keys[$lower])) {
            $key = $this->keys[$lower];
        } else {
            $this->keys[$lower] = $key;
        }

        unset($this->kept[$key]);
        if (!$accepted && $this->flowData->pipeline->keepsEvidenceKey($key)) {
            $this->kept[$key] = true;
        }

        if ($accepted || isset($this->kept[$key])) {
            // A key accepted now may have been unaccepted when it was first
            // set, which happens where an element resolves its filter after
            // the Evidence was set, so the earlier copy goes.
            unset($this->unaccepted[$key]);
            $this->evidence[$key] = $value;

            return;
        }

        unset($this->evidence[$key]);
        $this->unaccepted[$key] = $value;
    }

    /**
     * Helper function to set multiple pieces of evidence from an array.
     *
     * @param array<string, int|string> $array
     */
    public function setArray($array): void
    {
        if (!is_array($array)) {
            $this->flowData->setError('core', new \Exception(Messages::PASS_KEY_VALUE));

            return;
        }

        foreach ($array as $key => $value) {
            $this->set($key, $value);
        }
    }

    /**
     * Extract evidence from a web request
     * No argument version automatically reads from current request using the
     * $_SERVER, $_COOKIE, $_GET and $_POST globals.
     *
     * @param null|array<string, string> $server Key-value pairs for the HTTP headers
     * @param null|array<string, string> $cookies Key-value pairs for the cookies
     * @param null|array<string, string> $query Key-value pairs for the form parameters
     */
    public function setFromWebRequest(?array $server = null, ?array $cookies = null, ?array $query = null): void
    {
        if ($server === null) {
            $server = $_SERVER;
        }

        if ($cookies === null) {
            $cookies = $_COOKIE;
        }

        if ($query === null) {
            $query = static::queryFromRequest($server);
        }

        $evidence = [];
        $headers = [];

        foreach ($server as $name => $value) {
            if (substr($name, 0, 5) == 'HTTP_') {
                $key = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));

                $key = strtolower($key);

                $evidence['header.' . $key] = $value;
                $headers[$key] = (string) $value;
            }
        }

        // The authority of a request target in absolute form replaces the
        // Host header, as RFC 9112 section 3.2.2 requires. Where it names no
        // host, the request has none.
        $authority = self::authorityOf((string) ($server['REQUEST_URI'] ?? ''));
        if ($authority === '') {
            unset($evidence['header.host'], $headers['host']);
        } elseif ($authority !== null) {
            $evidence['header.host'] = $authority;
            $headers['host'] = $authority;
        }

        foreach (self::UNPREFIXED_HEADERS as $name => $key) {
            if (isset($server[$name]) && !isset($headers[$key])) {
                $headers[$key] = (string) $server[$name];
            }
        }

        foreach ($cookies as $key => $value) {
            $evidence['cookie.' . $key] = $value;
        }

        foreach ($query as $key => $value) {
            $evidence['query.' . $key] = $value;
        }

        if (isset($server['SERVER_ADDR'])) {
            $evidence['server.host-ip'] = $server['SERVER_ADDR'];
        }

        if (isset($server['REMOTE_ADDR'])) {
            $evidence['server.client-ip'] = $server['REMOTE_ADDR'];
        }

        // Protocol

        if (isset($server['HTTPS']) && ($server['HTTPS'] == 'on' || $server['HTTPS'] == 1) || isset($server['HTTP_X_FORWARDED_PROTO']) && $server['HTTP_X_FORWARDED_PROTO'] == 'https') {
            $protocol = 'https';
        } else {
            $protocol = 'http';
        }

        // The web request's view keeps the request's own protocol, so the
        // Referer below, which is the scheme of the page that made the
        // request, changes only the header.protocol Evidence.
        $requestProtocol = $protocol;

        // Override protocol with referer header if set

        if (isset($server['HTTP_REFERER']) && $server['HTTP_REFERER']) {
            $protocol = parse_url($server['HTTP_REFERER'], PHP_URL_SCHEME);
        }

        // Without a connection there is no protocol or scheme to give.
        if (self::hasConnection($server)) {
            $evidence['header.protocol'] = $protocol;
            if ($this->flowData->pipeline->acceptsRequestScheme()) {
                $evidence[self::REQUEST_SCHEME_KEY] = self::connectionScheme($server);
            }
        }

        $evidence += $this->requestLine($server);

        $this->setArray($evidence);

        $this->httpRequest = new HttpRequest(
            $headers,
            $cookies,
            $query,
            isset($_SESSION) && is_array($_SESSION) ? $_SESSION : [],
            (string) ($server['REMOTE_ADDR'] ?? ''),
            $requestProtocol,
            (string) ($server['REQUEST_METHOD'] ?? ''),
            self::pathOf((string) ($server['REQUEST_URI'] ?? ''))
        );
    }

    /**
     * The request line Evidence, from REQUEST_METHOD and REQUEST_URI, which
     * PHP's built-in server and NGINX with PHP-FPM fill with the method and
     * the request target as sent, except that NGINX leaves out the scheme
     * and the authority of a target in absolute form. The target is split at
     * its first ? with no decoding, and the query is empty when there is
     * none.
     * A target in absolute form, such as http://example.com/page, gives the
     * path after its authority, which is empty when it has none.
     * All three keys are given together, and only when an element in the
     * Pipeline accepts one of them, so a Pipeline that does not read the
     * request line carries none of it. The Pipeline decides that once and
     * keeps the answer, see Pipeline::acceptsRequestLine().
     *
     * @param array<string, mixed> $server The request's server values
     * @return array<string, string>
     */
    private function requestLine(array $server): array
    {
        if (!isset($server['REQUEST_METHOD'], $server['REQUEST_URI']) ||
            !$this->flowData->pipeline->acceptsRequestLine()) {
            return [];
        }

        $target = (string) $server['REQUEST_URI'];
        $target = self::absoluteForm($target)['rest'] ?? $target;
        $queryStart = strpos($target, '?');
        $path = $queryStart === false
            ? $target
            : substr($target, 0, $queryStart);

        return [
            self::REQUEST_METHOD_KEY => (string) $server['REQUEST_METHOD'],
            self::REQUEST_PATH_KEY => $path,
            self::REQUEST_QUERY_KEY => $queryStart === false
                ? ''
                : substr($target, $queryStart + 1),
        ];
    }

    /**
     * Whether the server values are those of a request that came on a
     * connection. Any one value of a request says so, as servers differ in
     * which they give. HTTP_PROXY does not, because it is also an environment
     * variable on the command line.
     *
     * @param array<string, mixed> $server The request's server values
     */
    private static function hasConnection(array $server): bool
    {
        foreach ($server as $name => $value) {
            if (in_array($name, self::REQUEST_VALUES, true) ||
                (strncmp((string) $name, 'HTTP_', 5) === 0 && $name !== 'HTTP_PROXY')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scheme of the connection the request came on. PHP has HTTPS as a
     * value that is not empty for a request made over HTTPS, and IIS gives
     * off for any other. No header and no request target takes part.
     *
     * @param array<string, mixed> $server The request's server values
     *
     * @see https://www.php.net/manual/en/reserved.variables.server.php
     */
    private static function connectionScheme(array $server): string
    {
        $https = $server['HTTPS'] ?? '';

        return empty($https) || strtolower((string) $https) === 'off' ? 'http' : 'https';
    }

    /**
     * The parts of a request target in absolute form, such as
     * http://example.com/page, each as sent. The rest is all that follows
     * the authority. An http or https target counts as one without the two
     * slashes too, with an empty authority. It is null for any other target.
     *
     * @return null|array{scheme: string, authority: string, rest: string}
     */
    private static function absoluteForm(string $target): ?array
    {
        if (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*):(?://([^/?#]*))?~', $target, $match) !== 1) {
            return null;
        }
        $scheme = strtolower($match[1]);
        if (!isset($match[2]) && !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'authority' => $match[2] ?? '',
            'rest' => substr($target, strlen($match[0])),
        ];
    }

    /**
     * The host and any port of a request target in absolute form, as sent
     * and without any user information, which ends at the last @. It is
     * empty where an http or https target names no host, which RFC 9110
     * section 4.2.1 does not allow. It is null where the host comes from the
     * Host header.
     */
    private static function authorityOf(string $target): ?string
    {
        $form = self::absoluteForm($target);
        if ($form === null) {
            return null;
        }
        $userEnd = strrpos($form['authority'], '@');
        $authority = $userEnd === false ? $form['authority'] : substr($form['authority'], $userEnd + 1);

        // A port alone names no host.
        if ($authority !== '' && $authority[0] !== ':') {
            return $authority;
        }

        return in_array($form['scheme'], ['http', 'https'], true) ? '' : null;
    }

    /**
     * The path of a request target, being everything before the first ? or #,
     * left as sent.
     */
    private static function pathOf(string $target): string
    {
        $end = strcspn($target, '?#');

        return substr($target, 0, $end);
    }

    /**
     * The form parameters of the current request, with the names as the
     * browser sent them.
     *
     * PHP replaces a dot or a space in a parameter name with an underscore
     * when it fills $_GET and $_POST, so a request carrying 'id.usage'
     * arrives as 'id_usage' and the cloud service, which reads 'id.usage',
     * never sees it. The raw query string and, for a form encoded body, the
     * raw body are read again here so those names survive. A name PHP left
     * alone is taken from $_GET and $_POST as before, and where a name was
     * changed the changed one is dropped in favour of the name that was
     * sent.
     *
     * Only a name holding a dot is put back, see isDottedName(). A name
     * written in the array form, such as 'a[b]', is left to PHP, which
     * builds an array from it. A multipart body cannot be read a second
     * time, so a dotted name sent in one keeps the underscore PHP gave it.
     *
     * @param array<string, string> $server Key-value pairs for the HTTP headers
     * @return array<string, int|string>
     */
    protected static function queryFromRequest(array $server): array
    {
        // Merge the GET and POST parameters favoring the GET keys if there
        // are keys that conflict.
        $query = array_merge($_POST, $_GET);

        $sent = [];
        if (static::isFormEncodedPost($server)) {
            $sent = static::parseFormEncoded(static::rawBody());
        }

        // The query string is applied last for the same reason the GET
        // parameters win above.
        foreach (static::parseFormEncoded((string) ($server['QUERY_STRING'] ?? '')) as $name => $value) {
            $sent[$name] = $value;
        }

        foreach ($sent as $name => $value) {
            if (static::isDottedName($name) === false) {
                continue;
            }

            unset($query[static::asPhpGivesIt($name)]);
            $query[$name] = $value;
        }

        return $query;
    }

    /**
     * Whether the request carries a form encoded body, which is the only
     * body that can be read again as name and value pairs.
     *
     * @param array<string, string> $server Key-value pairs for the HTTP headers
     */
    protected static function isFormEncodedPost(array $server): bool
    {
        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return false;
        }

        // Some SAPI and proxy configurations pass the content type on only
        // as HTTP_CONTENT_TYPE. Reading CONTENT_TYPE alone left the body
        // unread on those, so a dotted name posted in a form body kept the
        // underscore with nothing to say the request had not been re-read.
        $contentType = $server['CONTENT_TYPE']
            ?? $server['HTTP_CONTENT_TYPE']
            ?? '';

        return strpos(
            strtolower((string) $contentType),
            'application/x-www-form-urlencoded'
        ) === 0;
    }

    /**
     * The body of the request exactly as it arrived. Overridden in tests,
     * because php://input cannot be written to.
     */
    protected static function rawBody(): string
    {
        $body = file_get_contents('php://input');

        return $body === false ? '' : $body;
    }

    /**
     * Reads form encoded text into name and value pairs, decoding both and
     * keeping every name exactly as it was sent. A repeated name takes the
     * last value, as PHP does. A name in the array form is skipped, because
     * PHP builds an array for it and this is not trying to replace that.
     *
     * Reading stops after max_input_vars names, which is where PHP itself
     * stops filling $_GET and $_POST. Without the limit a request could
     * carry any number of names past the point PHP would have given up, and
     * every one of them would be offered to every flow element in the
     * pipeline.
     *
     * @return array<string, string>
     */
    protected static function parseFormEncoded(string $raw): array
    {
        $values = [];
        $remaining = static::maxInputVars();

        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }

            if ($remaining <= 0) {
                break;
            }

            --$remaining;

            $split = strpos($pair, '=');
            $name = urldecode($split === false ? $pair : substr($pair, 0, $split));

            if ($name === '' || strpos($name, '[') !== false) {
                continue;
            }

            $values[$name] = $split === false
                ? ''
                : urldecode(substr($pair, $split + 1));
        }

        return $values;
    }

    /**
     * Whether a name sent by the browser is one whose dots are put back.
     *
     * A dot is put back because it separates the parts of the names the
     * cloud service reads, such as 'id.usage'. A space is not: no name the
     * service reads holds one, PHP strips a leading space rather than
     * replacing it so the name it gave could not be found to drop, and
     * putting the space back produced an evidence key with a space in it,
     * such as 'query.user agent' for a request sending 'user+agent', which
     * nothing downstream matches. A name holding both is left to PHP whole,
     * because putting back only the dot would leave PHP's name in place
     * beside it and the evidence would carry the parameter twice.
     */
    protected static function isDottedName(string $name): bool
    {
        return strpos($name, '.') !== false && strpos($name, ' ') === false;
    }

    /**
     * The name PHP gives a parameter in $_GET and $_POST. Only a name
     * holding a dot and no space reaches here, see isDottedName(), so
     * replacing the dot is the whole of it.
     */
    protected static function asPhpGivesIt(string $name): string
    {
        return str_replace('.', '_', $name);
    }

    /**
     * How many parameters PHP itself would keep from one input source,
     * which is how many are read from the request here.
     *
     * ini_get returns false where the setting cannot be read, and a value
     * of zero or less would drop every parameter, so PHP's documented
     * default stands in for both.
     */
    protected static function maxInputVars(): int
    {
        $configured = (int) ini_get('max_input_vars');

        return $configured > 0 ? $configured : self::DEFAULT_MAX_INPUT_VARS;
    }

    /**
     * Get a piece of evidence by key, in any letter case.
     *
     * @return null|int|string|HttpRequest
     */
    public function get(string $key)
    {
        $lower = strtolower($key);
        if ($lower === self::HTTP_REQUEST_KEY) {
            return $this->httpRequest;
        }

        $stored = $this->keys[$lower] ?? null;

        return $stored === null ? null : ($this->evidence[$stored] ?? null);
    }

    /**
     * Get all evidence an element accepts and the query values the Pipeline
     * keeps, apart from the web request that get() returns under
     * server.http-request.
     *
     * @return array<string, int|string>
     */
    public function getAll(): array
    {
        return $this->evidence;
    }

    /**
     * The values an element in the Pipeline accepts, without the ones that
     * are only kept. The JavaScript served to the browser and the client
     * side cache key are made from these.
     *
     * @return array<string, int|string>
     */
    public function getAllAccepted(): array
    {
        return array_diff_key($this->getAll(), $this->kept);
    }

    /**
     * Every value set on this Flow Data, both the values an element accepts
     * and the values none does, apart from the web request that get()
     * returns under server.http-request.
     *
     * A Cloud Request Engine sends this, as the Processing section of the
     * cloud request engine specification requires. No other reader wants
     * it, because an unaccepted value is one no element in the Pipeline
     * asked for.
     *
     * The values no element accepts come first. The request keeps the last
     * value given for a field, so where one of them and an accepted value
     * give the same field, the accepted value is sent.
     *
     * @return array<string, int|string>
     */
    public function getAllIncludingUnaccepted(): array
    {
        return array_merge(
            $this->unaccepted,
            array_intersect_key($this->evidence, $this->kept),
            $this->getAllAccepted()
        );
    }
}
