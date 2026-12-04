> [!IMPORTANT]
> This package is developed in the monorepo https://github.com/51Degrees/51degrees-php, under `location/`. The repository `location-php` is now the read-only Packagist mirror of `51degrees/fiftyone.geolocation`, published from the monorepo from version 4.5.203. Please refer to the monorepo for issues and PRs.

# 51Degrees Geo-Location Engines

![51Degrees](https://raw.githubusercontent.com/51Degrees/51degrees-php/main/.github/images/logo-160.png "Data rewards the curious") **Pipeline API**

[Developer Documentation](https://51degrees.com/documentation/_reverse_geocoding__quickstart.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.geolocation&utm_term=51degrees-geo-location-engines "developer documentation")

## Introduction

This repository contains the geo-location engines for the PHP implementation of the Pipeline API.

## Prerequisites

The Pipeline engines are written in PHP and target PHP 7.4 and later.

## Packages
- **geoLocation** - A PHP engine which retrieves geo-location results by consuming data from the 51Degrees cloud service.
- **geoLocationPipelineBuilder** - Contains the geo-location engine builders.

## Installation

You can either reference the projects in this repository or you can reference the [Composer][composer] packages in your project:

```
"require": {
    "51degrees/fiftyone.geolocation": "@dev",
    ...
```

Make sure to select the latest version from [Composer.][composer]

#### Configuration Options

 - String ``type`` - The name of the type of geolocation service to use.
 - String ``resourceKey`` - Resource Key is evidence used within the Cloud service for monitoring usage. [Obtain a resource key](https://51degrees.com/configure?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.geolocation&utm_term=configuration-options).
 - Array ``restrictedProperties`` - The properties to populate values for in the result (all are populated by default).

## Examples

Examples can be found in the `examples` folder. See below for a list of examples.

|Example|Description|Implementation|
|-------|-----------|------------|
|gettingstarted.php|This example uses geo-location to determine the country from a longitude and latitude.|Cloud|
|configurefromfile.php|This examples creates a pipeline from a configuration file to set up geo-location.|Cloud|
|combiningservices.php|This example uses geo-location alongside device detection to determine the country and device.|Cloud|
|webIntegration.php|This example demonstrates how to integrate the geo-location solution into a website.|Cloud|

Ensure the `_51DEGREES_RESOURCE_KEY` environment variable is set to your resource key prior to running the example scripts.

To run the examples, go to the `examples` directory and run:

`php -S localhost:5151`

The examples will now be available to view in a browser. For example, the cloud getting started example will be available
by browsing to `localhost:5151/cloud/gettingstarted.php`.

## Tests

In this repository, there are tests using phpunit. 
You will need to install the package dependencies to run them:

`composer install`

To run the tests with PHPUnit 9.6, then call:

`phpunit --fail-on-warning --log-junit test-results.xml`

## Project documentation

For complete documentation on the Pipeline API and associated engines, see the [51Degrees documentation site][Documentation].

[Documentation]: https://51degrees.com/documentation/index.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.geolocation&utm_term=project-documentation
[composer]: https://packagist.org/packages/51degrees/fiftyone.geolocation

## Find out more

- [Geolocation](https://51degrees.com/geolocation?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.geolocation&utm_term=find-out-more-geolocation)
- [Reverse geocoding documentation](https://51degrees.com/documentation/_reverse_geocoding__quickstart.html?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.geolocation&utm_term=find-out-more-documentation)
- [Pricing](https://51degrees.com/pricing?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-php&utm_content=fiftyone.geolocation&utm_term=find-out-more-pricing)
- https://github.com/51Degrees/51degrees-php
