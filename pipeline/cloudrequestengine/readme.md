> [!IMPORTANT]
> This package is developed in the monorepo https://github.com/51Degrees/51degrees-php, under `pipeline/cloudrequestengine/`. The repository `pipeline-php-cloudrequestengine` is now the read-only Packagist mirror of `51degrees/fiftyone.pipeline.cloudrequestengine`, published from the monorepo from version 4.5.203. Please refer to the monorepo for issues and PRs.

# 51Degrees PHP Cloud Request Engine

![51Degrees](https://raw.githubusercontent.com/51Degrees/51degrees-php/main/.github/images/logo-160.png "Data rewards the curious") **PHP Pipeline API**

[Developer Documentation](https://51degrees.com/documentation/_pipeline_api__concepts__pipeline_basics.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.pipeline.cloudrequestengine&utm_term=51degrees-php-cloud-request-engine "developer documentation")

## Introduction
This project contains the source code for the CloudrequestEngine for the PHP implementation of the 51Degrees Pipeline API.

The Pipeline is a generic micro-services aggregation solution with the ability to add a range of 51Degrees and/or custom plug ins (Engines) 

## Examples

[examples/CloudEngine.php](examples/CloudEngine.php) creates a cloud engine,
being a flow element whose results come from a call to a remote service. The
Cloud Request Engine sends the date of birth to a star sign service and the
engine reads the star sign from the answer. The service is
[examples/StarSignService.php](examples/StarSignService.php), which answers in
the shape the 51Degrees cloud service does. The example starts it with PHP's
built-in web server on a free port of the same machine and stops it at the
end, so the example needs no settings, no resource key and no network. Run it
from this folder.

```
composer install
php examples/CloudEngine.php
```

`tests/ExampleTests.php` runs it in its own PHP with no settings, as CI does.

Two Human Confidence gates stand in front of a retailer's product pages and
price API, using only PHP and its curl extension. Each is one file that PHP's
built-in web server routes every request to. Run either from this folder,
then open http://localhost:5151/products/1.

- [examples/HumanConfidenceGate.php](examples/HumanConfidenceGate.php) sends
  an unchecked session a holding page that loads the 51Degrees script with
  the Resource Key, and redeems the sealed value the page posts back with the
  License Key, on the server. With `_51DEGREES_GA4_MEASUREMENT_ID` and
  `_51DEGREES_GA4_API_SECRET` set, the holding page sends its GA4 client ID
  and session ID with the sealed value, and the server sends the level to
  GA4 as `derived_humanconfidence` on the page's `fod` event, through the
  Measurement Protocol. Run with no Resource Key, it says where to create one
  and ends.

  ```
  _51DEGREES_RESOURCE_KEY=... _51DEGREES_LICENSE_KEY=... php examples/HumanConfidenceGate.php
  ```

- [examples/HumanConfidenceJa4Gate.php](examples/HumanConfidenceJa4Gate.php)
  is for a host whose TLS terminator or load balancer reports the visitor's
  JA4 and HTTP/2 settings in request headers. It has no holding page, and
  sends what the server measures to the cloud.

  ```
  _51DEGREES_LICENSE_KEY=... _51DEGREES_JA4_HEADER=x-ja4 _51DEGREES_H2_HEADER=x-h2 php examples/HumanConfidenceJa4Gate.php
  ```

`tests/HumanConfidenceGateTests.php` serves each gate pointed at a stand-in
for the cloud service, so it needs no key and no network.

## What is sent

The engine sends `server.request-scheme` and the `Forwarded`, `X-Origin-Proto`,
and `X-Forwarded-Proto` headers only where the Cloud service lists them. They
say how the request reached your server.

## Human Confidence

Add a `DerivedCloudEngine` after the Cloud Request Engine and read
`HumanConfidence` and `HumanConfidenceSource` from its `derived` Element
Data. Through the web browser, HumanConfidence always reaches the page as a
sealed result, whether it is `Passive` or `Active`, and the engine redeems
it. Your code never redeems one.

1. For each page, call `newPage()` on a `HumanConfidenceTransactions`.
   Load the client script from the page's `scriptUrl()`, which carries a
   new transaction, and give the page its `pageId()`.
2. Have the page send the sealed result back as the parameter
   `humanconfidence`, with its page id as `humanconfidencepage`, every
   time the client script completes. The page never reads
   HumanConfidenceSource to decide whether to send it. These are the lines
   the page needs, with `$page` the page from step 1:

   ```php
   <script src="<?= htmlspecialchars($page->scriptUrl($api, $resourceKey)) ?>"></script>
   <script>
   fod.complete(function (data) {
     var body = new URLSearchParams();
     body.set("humanconfidence", (data.derived || {}).humanconfidence || "");
     body.set("humanconfidencepage", <?= json_encode($page->pageId(), JSON_HEX_TAG) ?>);
     fetch("humanconfidence", { method: "POST", body: body });
   });
   </script>
   ```

   Here `humanconfidence` is the address on your server that processes
   the request with the Pipeline.
3. Process that request with the Pipeline as usual. HumanConfidence is the
   redeemed `High`, `Medium`, or `Low`, and HumanConfidenceSource is the
   `Passive` or `Active` the sealed result carries. Where the sealed result
   could not be redeemed, HumanConfidence is `Medium` and
   HumanConfidenceSource has no value, with a message that says why.

Redeeming needs a License Key in the engine's `licenseKey` setting. Each
page id redeems once. Where the request has no page id, or one with no
transaction kept for it, the sealed result isn't sent, HumanConfidence
is `Medium`, and HumanConfidenceSource has no value. Only a query parameter or form field carries a sealed result.
One sent as a header or a cookie is never sent on or cached, and no
transaction from that request is sent either. The answer to a request that has a
sealed result, a transaction, or a challenge, or a transaction kept for its page,
is not cached. It is neither served from the engine's cache nor stored in it. A
sealed result redeems within 10 seconds
of being made. The transactions are kept in files in the system's
temporary folder. Where a
site runs on more than one machine, give `HumanConfidenceTransactions` a
folder they share, and pass it to the engine as its
`humanConfidenceTransactions` setting.

The folder must be one the user the site runs as owns, and no one else can
open. On Linux and macOS a folder that's there already and belongs to
another user, or that its group or other users can use (anything but mode
`0700`), is refused: `newPage()` throws, naming the folder, and nothing is
redeemed from it. A folder that is a link is refused everywhere. PHP can't
read a folder's owner or access list on Windows, so there only the link is
checked, and the default folder is in the user's own temporary folder.

The engine writes `(hidden)` for the License Key, and `[withheld]` for a sealed
result or a transaction, in its errors and log entries, and in the entry the
Pipeline writes about an error of any other element. An exception your own HTTP
client throws is thrown again as the same object, with its message and the text
in its stack trace written the same way. In a `CloudRequestException` so are its
errors and warnings, and the License Key in its headers. Nothing else in the
exception is changed. The message of a property with no value is written the same
way.

A `DerivedCloudEngine` can also go in a Pipeline with no Cloud Request
Engine. Nothing is redeemed then. A request with a sealed result reads
`Medium`, and HumanConfidenceSource has no value, and any other request gives both Properties with no
value and the reason. The entry the Pipeline writes about an error of any
element has `[withheld]` for a sealed result or a transaction in the request's
Evidence. To get the redeemed value, add the Cloud Request Engine before it.

A page whose request names HumanConfidence also gets the browser tests, so the
client script's complete handlers run later than they otherwise would, by the
time the tests take and one more request. A page can read the first
response's Properties sooner through its change handlers.

Where a page sets a Content Security Policy, it must allow these for the
browser tests to run. Otherwise HumanConfidenceSource stays `Passive`.

| Directive | Must allow |
|-----------|------------|
| `script-src` | The cloud service's host, and `'unsafe-eval'` |
| `connect-src` | The cloud service's host |
| `worker-src` | `blob:` |

## Tests

To run the tests in this repository, make sure PHPUnit 9.6 is installed then, in the root of this repo, call:

```
phpunit --fail-on-warning --log-junit test-results.xml
```


## Development

When making changes to this repository, it may be necessary to link to a local development version of pipeline dependencies. For information on this, see [Composer local path](https://getcomposer.org/doc/05-repositories.md#path).

For exmaple, if a development version of `51degrees/fiftyone.pipeline.core` was stored locally, the location would be added with:

```
"repositories": [
	{
		"type": "path",
		"url": "../../path/to/packages/pipeline-php-core"
	}
]
```

then the dependency changed to:

```
"51degrees/fiftyone.pipeline.core": "*"
```

## Find out more

- [Build your own](https://51degrees.com/build-your-own?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.pipeline.cloudrequestengine&utm_term=find-out-more-build-your-own)
- [Pipeline API documentation](https://51degrees.com/documentation/_pipeline_api__concepts__pipeline_basics.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.pipeline.cloudrequestengine&utm_term=find-out-more-documentation)
- [Pipeline API examples](https://51degrees.com/documentation/_pipeline_api__examples__index.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.pipeline.cloudrequestengine&utm_term=find-out-more-examples)
- [Cloud service documentation](https://51degrees.com/documentation/_services__cloud__index.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.pipeline.cloudrequestengine&utm_term=find-out-more-cloud-service)
- https://github.com/51Degrees/51degrees-php
