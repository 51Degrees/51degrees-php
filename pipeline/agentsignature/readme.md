# 51Degrees Pipeline Agent Signature (PHP)

`AgentSignatureElement` for the 51Degrees Pipeline API reads the three HTTP
request headers an automated agent sends when it signs a request under the
IETF Web Bot Auth protocol, `Signature`, `Signature-Input` and
`Signature-Agent`. It checks the signature against a key the agent
publishes, and reports what the signature proves under the element data key
`agent-signature`. The
[agent signature element specification](https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md)
describes every step.

A request that carries a Web Bot Auth signature says it was sent by an
automated agent, whether or not the signature checks out. So the element
also sets `IsCrawler` true in the device detection data, whatever device
detection read from the User-Agent. Human Confidence, which runs after it,
then gives Low.

## When a request carries a Web Bot Auth signature

A request carries one when it has both `Signature` and `Signature-Input`,
and a member of `Signature-Input` has a value that is an Inner List with
`tag="web-bot-auth"` among its parameters, and the member of `Signature`
with the same label holds a Byte Sequence. Whether the signature checks out
does not matter, so every Invalid, Unverified, Timeout and Verified outcome
with such a signature sets `IsCrawler`. `Signature-Agent` does not matter
either. A request with neither header, with one of them alone, with a
header that cannot be read, or whose signatures carry another tag or none,
leaves `IsCrawler` as device detection set it.

## Using it

Add the element after device detection. Where device detection comes after
it, the element writes a warning when the Pipeline is built, and a signed
request keeps the `IsCrawler` that device detection gives.

```php
use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\devicedetection\DeviceDetectionOnPremise;

$pipeline = (new PipelineBuilder())
    ->add(new DeviceDetectionOnPremise())
    ->add(new AgentSignatureElement())
    ->build();

$flowData = $pipeline->createFlowData();
$flowData->evidence->setFromWebRequest();
$flowData->process();

echo $flowData->get('agent-signature')->get('AgentSignature')->value;
echo $flowData->get('device')->get('IsCrawler')->value ? 'crawler' : 'not a crawler';
```

Where the Pipeline has no device detection, the element writes nothing
there, adds no error, and still gives its own properties.

Where the request target is in absolute form, such as
`http://example.com/page`, a signature covers the target's authority rather
than the `Host` header, so a web server that leaves the authority out of
`REQUEST_URI`, as NGINX does with PHP-FPM, must pass it as `HTTP_HOST`.
With NGINX 1.29.3 or later, add this line beside the other `fastcgi_param`
lines.

```nginx
fastcgi_param HTTP_HOST $host$is_request_port$request_port;
```

An earlier NGINX doesn't have these two variables. There,
`fastcgi_param HTTP_HOST $host;` passes the host without its port, which
suits a site on the default port only.

## Properties

| Name | Description |
|---|---|
| AgentSignature | The outcome, one of Absent, Invalid, Unverified, Timeout and Verified. Always has a value. |
| AgentSignatureReason | Why the outcome is what it is, one of the reason codes in the specification. Always has a value. |
| AgentSignatureAgent | The `Signature-Agent` member value as the agent sent it. |
| AgentSignatureKeyId | The `keyid` signature parameter. |
| AgentSignatureAlgorithm | The algorithm settled on, such as `ed25519`. |
| AgentSignatureCreated, AgentSignatureExpires | The `created` and `expires` parameters, as `DateTimeImmutable`. |
| AgentSignatureNonce | The `nonce` parameter. Checking that a nonce is not reused is for the caller. |
| AgentSignaturePurpose | What the agent says it uses fetched pages for. |
| AgentSignatureName, AgentSignatureProductToken, AgentSignatureCardUrl | From the agent card, where there is one. |

Each is an `AspectPropertyValue`, which says why where it has no value.

## Settings

`AgentSignatureElementBuilder` has a setter for each setting, such as
`setWaitBudget`, and the constructor takes the settings by name in any
letter case, as a Pipeline configuration file gives them under
`BuildParameters`. Periods are whole milliseconds, from 0 to one year.

| Setting | Default | Notes |
|---|---|---|
| CacheSize | 1000 | The number of key directories held. |
| CacheLifetime | 86400000 | How long a fetched key directory is used for, 24 hours. A shorter `Cache-Control: max-age` is used where the response gives one. |
| NegativeCacheLifetime | 300000 | How long a failed fetch is remembered for, 5 minutes. |
| WaitBudget | 350 | How long a request waits, in all, for the key directories and agent cards its signatures need, before it reports Timeout. On a site with little traffic, set it high enough to read a registry or a card in one go, as servers may close a connection that's left open until the next request. |
| FetchTimeout | 5000 | The time limit on each fetch. For an agent's keys that's from when the fetch started, and one that isn't done by then is started again. For registries and cards, only time that a request spent waiting counts ([see below](#registries)). |
| ClockSkew | 60000 | The tolerance on `created` and `expires`. |
| MaxLifetime | 0 | The longest a signature may be valid for. 0 sets no limit. |
| Registry | none | The address of a registry of agent cards, or a list of them. |
| AllowLegacySignatureAgent | true | Whether `Signature-Agent` may be a bare quoted string. |
| AllowInlineDirectory | false | Whether a key set carried in a `data:` URI is used. Turn it on only where every caller is trusted, such as a test harness. |
| TrustForwardedEvidence | false | Whether a signature forwarded under the `query.` prefix is checked. Turn it on only in a service that receives forwarded Evidence and that no browser can reach. Turning it on also means the scheme is the one in the gateway's headers, as explained below. With it off, a request without signature headers whose query Evidence holds a Web Bot Auth signature is Unverified with the ForwardedNotTrusted reason. That signature is not checked, and says nothing about the sender. |
| FixedScheme | none | The scheme of every request to the site, either `http` or `https`. |
| MaxResponseBytes | 262144 | The most read from a key directory, agent card or registry. |
| LookupPhpPath | found | The PHP command-line binary the element's own client looks host names up with, in a process of its own. Without it, PHP itself where it runs from the command line, and otherwise `php` in PHP's own bin folder. |
| HttpClient | curl | An `Http\HttpClient` to fetch with, in code only. The one the element makes for itself uses the curl extension and never follows a redirect. The time limit it is given counts only the time the element waits on a request. |
| Clock | the system clock | A callable giving the time in seconds that `created` and `expires` are compared with, and that the warnings in a supplied cache are timed by, in code only. How long a directory is kept does not follow it. |
| Cache | none | A PSR-16 cache that keeps key directories, and which failed fetches were warned of, between requests, in code only. See below. |

## The scheme of a request

The scheme decides `@scheme`, `@target-uri`, and which port `@authority`
leaves out. The element has four sources for the scheme and takes the first
that applies:

1. `FixedScheme`, if set.
2. The scheme the gateway's headers give, when `TrustForwardedEvidence` is
   on. That scheme comes from `X-Origin-Proto`, from the last value of
   `X-Forwarded-Proto`, and from the `proto` of the last element of
   `Forwarded`. The gateway has to set each of these headers on every
   request, or remove the one the sender gave. A `Forwarded` whose last
   element has no `proto` is skipped. The scheme is not known when:
   - two of the headers differ
   - a header is empty or cannot be parsed
   - a header gives anything but `http` or `https`, which a list in
     `X-Origin-Proto` does
3. `server.request-scheme`, the scheme of the connection, which
   `setFromWebRequest` takes from `$_SERVER['HTTPS']`. When `$_SERVER` holds
   no request, `server.request-scheme` is left out, and so is
   `header.protocol`. `$_SERVER` holds a request when any header is there, or
   any of `REQUEST_METHOD`, `REQUEST_URI`, `SERVER_PROTOCOL`, and
   `GATEWAY_INTERFACE`.
4. `header.protocol`, for Evidence set without `server.request-scheme` and
   without any of the three headers in source 2.

If the source the element reads gives anything but `http` or `https`, no later
source is read and the scheme is not known.

A site needs `FixedScheme` when its gateway takes HTTPS and passes requests on
over HTTP. Without a known scheme, a signature that needs one is Unverified
with the ComponentUnavailable reason. For a forwarded signature, the scheme is
always `query.protocol`.

Without a fixed scheme, `server.request-scheme` and the three headers are part
of the `ETag` of a client-side response. Neither `server.request-scheme` nor
the headers are in the list of accepted Evidence. `Vary` names the three
headers only when `TrustForwardedEvidence` is on.

## Keys and caching in PHP

Each element keeps the key directories it fetched for as long as it is in
use. That is the default, and it needs nothing set. PHP keeps nothing
between requests, so where the Pipeline is built for each request, as on a
site served by PHP-FPM, each request fetches the directory again.

To keep the directories between requests, supply a PSR-16 cache, a
`Psr\SimpleCache\CacheInterface`.

```php
use fiftyone\pipeline\agentsignature\AgentSignatureElementBuilder;

$element = (new AgentSignatureElementBuilder())
    ->setCache($cache)
    ->build();
```

The element writes a directory to that cache, as plain values, once a signature
has verified with it, and an element built for a later request uses it while it
is younger than the cache lifetime, without fetching it again. A directory that
could not be read, or that no signature has verified with, is not written. The
cache receives one entry for each key address a signature has verified with,
each up to the maximum response size, and up to 2,000 small entries for the
warnings of failed fetches, so give it a size limit of its own rather than
sharing a store the application needs. Each directory entry has a time to live
of twice the cache lifetime, because keys already held answer for one more
lifetime while refreshes fail. Warnings get 60 minutes. On Linux, processes on
one host measure how old a directory entry is on a clock that setting the system
time does not move. Elsewhere, and between hosts, its age comes from the system
time, so keep the clocks of hosts that share a cache in step. A cache that fails
to read or write is left out, and the element's own cache answers. The package
suggests `psr/simple-cache` rather than requiring it, so an application that
supplies no cache installs nothing more.

A key directory or agent card that is fetched and cannot be read has one
warning in the log for each address and kind of document, for up to 1,000 of
them, and is logged at debug level after that. The kinds are a directory, the
keys at a `jwks_uri`, and an agent card. An address the element does not fetch,
or has no time left to fetch, is logged at debug level only. The addresses are
forgotten 60 minutes after the first of them, so the limit is for each hour,
and an address that still fails then has a warning again. With an HTTP client
of your own, a host name that resolves to an address that may not be fetched
counts as a failed fetch, so it is logged as a warning. The limit is for each
element in each PHP process.

Where a PSR-16 cache is supplied, every request that shares the cache also
shares one limit. The cache has 1,000 places, and the address and kind of
document choose one. A failure has a warning where its place is empty, and
then fills it for 60 minutes. Two addresses can share a place, and while it is
filled a failure of either is logged at debug level only. PSR-16 has no way to
fill a place and check it in one step, so a request reads back what it wrote,
and one whose place another request has filled since is logged at debug level.
Requests that fill the same place at almost the same moment can still each
write a warning. PHP processes that share a cache therefore share the limit
only as closely as the cache allows, and the most is 1,000 warnings an hour
for each process. A cache that fails leaves each element its own limit.

The warnings of a Timeout and of a shared secret algorithm have the same limit
for each element, with a supplied cache and without one.

The text of a log entry about a key address, a key id, or a fetch that a request
needed comes from `errorLogText()` of each Flow Element in the Pipeline. Where a
later request finishes a fetch, the entry about it gives a short reason of the
element's own.

The agent cards a registry names follow the same rules with a count of their
own, so they take no place among the 1,000 that requests name. Each read of a
registry ends with one warning that gives how many of its cards could not be
read, if any.

Log entries for a registry, or for a card it lists, show the address up to the
query. Two cards that differ only in the query each get a warning, and both
warnings read the same. If your HTTP client throws or gives an error of its own,
the reason is "the request failed".

A request waits for its fetches for one wait budget in all, across every
signature it checks, and an agent card gets only the time the key directories
leave. A fetch that has not finished then is left as it is, and the next request
from that agent that uses the same element carries it on. So the first request
from an agent can report Timeout, which is not a fault. A fetch runs only while
a request waits on it. For an agent's keys the fetch timeout counts from when
the fetch started, so one left for longer than that is started again by the next
request rather than counted as a failure. Where a directory older than the cache
lifetime is refreshed, the request waits on the refresh for the wait budget.
Where the refresh has not finished by then, or has failed, the directory last
fetched answers while it is less than twice the cache lifetime old. An element
holds at most 20 unfinished fetches for agents' keys, each with its connection
open. If a request needs one more, it uses the directory from last time, or
reports Timeout if there isn't one that's recent enough. A fetch past its fetch
timeout is ended by the next request the element processes. Reading a registry
doesn't use up any of the 20. The element's `close` method, which
`Pipeline::close` calls, ends every fetch that has not finished.

The element's own client looks up each key address's host name itself,
once, checks each address it gets, and connects only to one that passed,
with no proxy. The address rule is the IANA Special-Purpose Address
Registries' (RFC 6890 sections 2.2.2 and 2.2.3, with globally reachable as
RFC 8190 section 2.1 defines it), and a multicast or IPv6 site-local
(RFC 3879) address is refused too.
The lookup runs in a PHP process of its own, which the client starts with
`proc_open` and reads without waiting on it, so a request waits for the
lookup only for the wait budget and then reports Timeout. The process is
stopped where the fetch timeout ends first, or where the request no longer
needs it. The client runs it with the PHP command-line binary that the
`LookupPhpPath` setting names. Without that setting, it uses PHP itself
where PHP runs from the command line, and otherwise `php` in PHP's own bin
folder, as under FPM the running binary is not the command-line one.

Where `proc_open` is disabled, or no command-line binary is found, as where
`open_basedir` leaves PHP's bin folder out, the client looks the name up on
the request, and the request waits for the lookup to end. It reports
Timeout where the lookup gave an address that passed, and Unverified with
DirectoryUnavailable where it gave none, gave only addresses that are
refused, or used up the fetch timeout. Setting `LookupPhpPath` to the
command-line binary, with `proc_open` allowed, keeps the lookup off the
request. A `LookupPhpPath` that is not a file PHP can run is refused when
the element is built.

A lookup process that cannot start, ends with an error, prints more than
64 KB or no list of addresses, or gives output `stream_select` cannot
wait on fails the fetch with the reason "the name lookup process failed",
and the request reports Unverified with DirectoryUnavailable. A process
still running when PHP runs its shutdown functions is stopped then, which
PHP also does where the request ended with an error.

### Registries

A registry is good for an hour from when it was fetched, and so is each card.
After that they're read again, but only once a signature arrives that names a
key directory or a `jwks_uri`. On a quiet site nothing gets fetched.

If the card a request needs has been read already, there's no wait. If it
hasn't, the request waits for it up to the wait budget and then falls back to
the previous read's copy, as long as that is still within its hour. Whatever is
left of the read is picked up by the next request that needs a card.

A registry or card that fails is skipped with a warning, until the next read.
You only lose the card properties. Fetches fail by an error or a dropped
connection, or by running out of `FetchTimeout`, which is counted over every
request that waited. With lots of dead cards in a registry, a full read can take
a long time, though no single request ever waits longer than its budget.

Should two cards have the same keys, the first in the list wins. With several
registries, it's the first one in your settings that has such a card.

With `WaitBudget` at 0, nobody waits, so the gaps between requests are counted
instead, each up to 1/20 of `FetchTimeout`. A dead registry is given up on after
about 20 requests that wanted a card.

## Human Confidence on a data file without IsCrawler

The element sets `IsCrawler` where device detection gave none, as with the
free Lite data file. Human Confidence checks when the Pipeline is built that
device detection supplies every property it reads, and the element does not
count. So a Pipeline whose device detection has no `IsCrawler` cannot run
Human Confidence, as with the .NET derived property element. The Lite file
also lacks the other device properties Human Confidence reads.

## Requirements

PHP 8.0 or later with the sodium, OpenSSL and JSON extensions, and curl for
the client the element makes for itself. The package requires
`51degrees/fiftyone.pipeline.core`.

## Tests

```bash
cd pipeline/agentsignature
phpunit --testsuite Unit
```

`tests/ParityTests.php` runs `tests/fixtures/web-bot-auth-corpus.json`, the
requests the .NET Agent Signature Element was given and what it answered,
and checks this element gives the same status, reason and `IsCrawler`.
`device-detection/onpremise/tests/AgentSignatureTests.php` runs the element
after on-premise device detection from a data file.
