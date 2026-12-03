/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2019 51 Degrees Mobile Experts Limited, Davidson House,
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

// The engine is built once, when PHP starts, and is supported only where PHP
// serves each request from a process forked after that, as Apache with the
// prefork MPM and php-fpm do. A thread-safe (ZTS) PHP would share the engine
// between threads instead, so the build stops here. The wrapper includes
// php.h first, which defines ZTS for a thread-safe PHP.
%{
#ifdef ZTS
#error "The 51Degrees device detection extension needs a non-thread-safe (NTS) PHP, and this PHP is thread-safe (ZTS). Build it for Apache with the prefork MPM and mod_php, or for php-fpm, with a non-thread-safe PHP."
#endif
%}

/*
 * A collection's configuration, from a getter such as getStrings, is a copy
 * that still points into the configuration it comes from, and the engine's
 * metadata and list of evidence keys are part of the engine. So each returned
 * object holds the object it comes from, which PHP then frees only after the
 * returned object, as in (new ConfigHashSwig())->getStrings()->getCapacity().
 * The object is held in the returned object's own property table, under a
 * protected name, as the class takes no properties from PHP code.
 */
%{
    static void hash_hold_owner(zval *result, zval *owner) {
        if (Z_TYPE_P(result) != IS_OBJECT || Z_TYPE_P(owner) != IS_OBJECT) {
            return;
        }
        HashTable *properties = Z_OBJPROP_P(result);
        Z_ADDREF_P(owner);
        zend_hash_str_update(properties, "\0*\0owner", sizeof("\0*\0owner") - 1,
            owner);
    }
%}
%typemap(out, phptype="SWIGTYPE") CollectionConfig {
  CollectionConfig *resultobj = new CollectionConfig($1);
  SWIG_SetPointerZval($result, (void *)resultobj, $&1_descriptor, 1);
  hash_hold_owner($result, ZEND_THIS);
}
%typemap(out, phptype="?SWIGTYPE") MetaData *getMetaData,
    std::vector<std::string> *getKeys {
  SWIG_SetPointerZval($result, (void *)$1, $1_descriptor, 0);
  hash_hold_owner($result, ZEND_THIS);
}

/*
 * A null file name would reach the C library as a null string. It throws a
 * TypeError instead.
 */
%typemap(check) const char *fileName {
  if ($1 == NULL) {
    SWIG_exception(SWIG_TypeError, "The file name must be a string, not null.");
  }
}

%include "cxx/src/dd/hash/hash.i"

// Add a void constructor. This is not to be used, but a workaround for a bug
// in SWIG's PHP 5 generation (PHP 7 does not have this issue).
// Instead of generating:
//     __construct($a, $b=null,$c=null)
// so that __construct($resource) can be called, the code generated is:
//    __construct($a, $b, $c)
// meaning that the valid call to __construct($resource) fails as there are not
// enough arguments. This workaround allows no arguments to be passed, forcing
// SWIG to generate the __construct method with all the arguments being optional.
// Although this creates a constructor which only throws an exception, this
// shouldn't be an issue as the user never calls the constructor directly.
%extend EngineHash {
public:
	EngineHash() {
        throw runtime_error("This constructor should never be used.");
    }

};

// SWIG's PHP wrapper hands the stored pointer straight to the methods that
// EvidenceDeviceDetection inherits from std::map, without converting it to
// the map. The evidence classes have virtual methods, so the map sits after
// the vtable pointer and the inherited methods would read and write the wrong
// memory. These definitions take the pointer as an EvidenceDeviceDetection
// instead, and replace the inherited methods of the same names with the
// behaviour of SWIG's std_map.i.
%extend EvidenceDeviceDetection {
public:
    unsigned int size() const {
        return (unsigned int)self->size();
    }
    void clear() {
        self->clear();
    }
    const std::string& get(const std::string& key) throw (std::out_of_range) {
        std::map<std::string, std::string>::iterator i = self->find(key);
        if (i == self->end()) {
            throw std::out_of_range("key not found");
        }
        return i->second;
    }
    void set(const std::string& key, const std::string& value) {
        (*self)[key] = value;
    }
    void del(const std::string& key) throw (std::out_of_range) {
        std::map<std::string, std::string>::iterator i = self->find(key);
        if (i == self->end()) {
            throw std::out_of_range("key not found");
        }
        self->erase(i);
    }
    bool has_key(const std::string& key) {
        return self->find(key) != self->end();
    }
    bool is_empty() const {
        return self->empty();
    }
}

%{
    #include <string.h>
    #include <sys/stat.h>

    EngineHash *engine = NULL;
    ConfigHash *config = NULL;
    RequiredPropertiesConfig *properties = NULL;

    // The file loaded when php.ini does not set
    // FiftyOneDegreesHashEngine.data_file, when there is a file there.
    #define FIFTYONE_DEGREES_DEFAULT_DATA_FILE "/usr/lib/php5/51Degrees.hash"

    PHP_INI_BEGIN()
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.data_file", FIFTYONE_DEGREES_DEFAULT_DATA_FILE, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.required_properties", NULL, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.performance_profile", NULL, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.drift", "0", PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.difference", "", PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.allow_unmatched", NULL, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.use_predictive_graph", NULL, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.use_performance_graph", NULL, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.concurrency", "10", PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.update_matched_useragent", NULL, PHP_INI_ALL, NULL)
    PHP_INI_ENTRY("FiftyOneDegreesHashEngine.max_matched_useragent_length", NULL, PHP_INI_ALL, NULL)

    PHP_INI_END()

    // Whether the text of an on or off setting means on, read the way PHP
    // reads its own settings. "true", "yes" and "on" in any case, and text
    // starting with a number other than zero such as "1", are on, and
    // anything else, an empty value included, is off. PHP's ini parser turns
    // a bare true in php.ini into "1", so comparing with "true" alone would
    // read it as off.
    static bool settingIsOn(const char *value) {
        zend_string *text = zend_string_init(value, strlen(value), 1);
        bool on = zend_ini_parse_bool(text);
        zend_string_release_ex(text, 1);
        return on;
    }
%}

%immutable engine;
EngineHash *engine;

%minit {

    REGISTER_INI_ENTRIES();
    char *filePath = INI_STR("FiftyOneDegreesHashEngine.data_file");
    char *propertyList = INI_STR("FiftyOneDegreesHashEngine.required_properties");
    int drift = INI_INT("FiftyOneDegreesHashEngine.drift");
    int difference = INI_INT("FiftyOneDegreesHashEngine.difference");
    char *allowUnmatched = INI_STR("FiftyOneDegreesHashEngine.allow_unmatched");
    char *usePredictiveGraph = INI_STR("FiftyOneDegreesHashEngine.use_predictive_graph");
    char *usePerformanceGraph = INI_STR("FiftyOneDegreesHashEngine.use_performance_graph");
    int concurrency = INI_INT("FiftyOneDegreesHashEngine.concurrency");
    char *updateMatchedUa = INI_STR("FiftyOneDegreesHashEngine.update_matched_useragent");
    int maxUaLength= INI_INT("FiftyOneDegreesHashEngine.max_matched_useragent_length");

    config = new ConfigHash();
    // Always build the engine with the MaxPerformance (in memory) profile.
    // PHP is normally run under a process manager (for example Apache MPM
    // prefork or php-fpm) that serves each request from a child process forked
    // from the one this module was initialised in. Streaming profiles keep a
    // pool of open file handles, and forking copies those handles (together
    // with their current read positions) into every child. The shared handles
    // then corrupt each other's reads and can crash the worker (see GitHub
    // issue #38). Loading the whole data file into memory leaves no shared
    // handles, so MaxPerformance is the only safe profile for PHP. It is
    // enforced here so the engine can never be built in an unsafe mode, and the
    // PHP layer (DeviceDetectionOnPremise) raises a clear exception when a
    // different performance_profile is configured.
    config->setMaxPerformance();
    // Set the drift.
    if (drift != 0) {
        config->setDrift(drift);
    }
    // Set the difference.
    if (difference != 0) {
        config->setDifference(difference);
    }
    // Set allow unmatched.
    if (allowUnmatched != NULL) {
        config->setAllowUnmatched(settingIsOn(allowUnmatched));
    }
    // Set use predictive graph.
    if (usePredictiveGraph != NULL) {
        config->setUsePredictiveGraph(settingIsOn(usePredictiveGraph));
    }
    // Set use performance graph.
    if (usePerformanceGraph != NULL) {
        config->setUsePerformanceGraph(settingIsOn(usePerformanceGraph));
    }
	// Set concurrency.
    if (concurrency <= 0) {
        config->setConcurrency(10);
    }
    else {
        config->setConcurrency(concurrency);
    }
    // Set update matched User-Agent.
	if (updateMatchedUa != NULL) {
		config->setUpdateMatchedUserAgent(settingIsOn(updateMatchedUa));
	}
	// Set max matched User-Agent length.
	if (maxUaLength != 0) {
		config->setMaxMatchedUserAgentLength(maxUaLength);
	}
    // Set the required properties.
    if (propertyList != NULL) {
        properties = new RequiredPropertiesConfig(propertyList);
    }
    else {
        properties = new RequiredPropertiesConfig();
    }

    // PHP always starts. The engine is built only from a data file that
    // exists, and a file or settings it cannot be built from give a warning
    // rather than stopping PHP. With no engine, engine_get() gives null and
    // DeviceDetectionOnPremise says which setting to set. Leaving the setting
    // out, when there is no file at the default path, gives no warning.
    struct stat dataFileStat;
    bool dataFileSet = filePath != NULL && strlen(filePath) > 0;
    if (dataFileSet && stat(filePath, &dataFileStat) != 0) {
        if (strcmp(filePath, FIFTYONE_DEGREES_DEFAULT_DATA_FILE) != 0) {
            php_error_docref(NULL, E_WARNING,
                "There is no data file at '%s', which "
                "FiftyOneDegreesHashEngine.data_file names, so no device "
                "detection engine was built.",
                filePath);
        }
    }
    else if (dataFileSet) {
        try {
            engine = new EngineHash(
                filePath,
                config,
                properties);
        }
        catch (const std::exception &e) {
            php_error_docref(NULL, E_WARNING,
                "No device detection engine was built from '%s', which "
                "FiftyOneDegreesHashEngine.data_file names. %s",
                filePath, e.what());
        }
        catch (...) {
            php_error_docref(NULL, E_WARNING,
                "No device detection engine was built from '%s', which "
                "FiftyOneDegreesHashEngine.data_file names.",
                filePath);
        }
    }
}

%mshutdown {

    delete engine;
    delete properties;
    delete config;

    /*
     * The settings leave with the extension. PHP removes them itself only for
     * an extension with no shutdown function, and when a request that loaded
     * this one with dl() ends, PHP frees their names and default values, so
     * settings left behind are read after they are freed when PHP stops.
     */
    UNREGISTER_INI_ENTRIES();
}
