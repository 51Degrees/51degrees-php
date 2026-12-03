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

// Written by ci/compile-built-in-scripts.php from scripts/HumanConfidence.yaml. Do not edit.

return array (
  'sha256' => 'e6a15fb5dc85ea9ef6af7add8859f01a513c737fb415f42659cd62ccc544f39a',
  'script' => 
  array (
    'format' => 1,
    'name' => 'HumanConfidence',
    'version' => '0.10.0',
    'deprecated' => false,
    'deprecationNote' => NULL,
    'output' => 
    array (
      'Name' => 'HumanConfidence',
      'Description' => 'The confidence that the request came from a device being used by a human who is viewing the page. Returns one of High, Medium or Low. Where it can\'t be worked out, it has no value, with a message saying why.',
      'ValueType' => 'string',
      'IsList' => false,
      'Values' => 
      array (
        0 => 
        array (
          'Name' => 'High',
          'Description' => 'High confidence that the request is from a device being used by a human who is viewing the page.',
        ),
        1 => 
        array (
          'Name' => 'Medium',
          'Description' => 'The evidence is mixed and the request cannot be placed either way. A human may be viewing the page.',
        ),
        2 => 
        array (
          'Name' => 'Low',
          'Description' => 'Almost certainly no human is directly involved in viewing the page content.',
        ),
      ),
      'IsMandatory' => false,
      'IsObsolete' => false,
      'IsPopular' => true,
      'ExportValues' => true,
      'Category' => 'Human Detection',
      'Dependencies' => 
      array (
        0 => 'device.IsCrawler',
        1 => 'device.HasWebDriver',
        2 => 'device.IsHeadless',
        3 => 'device.IsVisible',
        4 => 'device.BrowserReleaseYear',
        5 => 'device.BrowserPreviewYear',
        6 => 'device.BrowserPreviewAge',
        7 => 'device.BrowserReleaseAge',
        8 => 'ip.HumanProbability',
        9 => 'ip.ConnectionType',
      ),
    ),
    'properties' => 
    array (
      0 => 
      array (
        'key' => 'device.iscrawler',
        'name' => 'device.IsCrawler',
        'type' => 'bool',
        'elementKey' => 'device',
        'propertyName' => 'IsCrawler',
      ),
      1 => 
      array (
        'key' => 'device.haswebdriver',
        'name' => 'device.HasWebDriver',
        'type' => 'bool',
        'elementKey' => 'device',
        'propertyName' => 'HasWebDriver',
      ),
      2 => 
      array (
        'key' => 'device.isheadless',
        'name' => 'device.IsHeadless',
        'type' => 'bool',
        'elementKey' => 'device',
        'propertyName' => 'IsHeadless',
      ),
      3 => 
      array (
        'key' => 'device.isvisible',
        'name' => 'device.IsVisible',
        'type' => 'bool',
        'elementKey' => 'device',
        'propertyName' => 'IsVisible',
      ),
      4 => 
      array (
        'key' => 'device.browserreleaseyear',
        'name' => 'device.BrowserReleaseYear',
        'type' => 'int',
        'elementKey' => 'device',
        'propertyName' => 'BrowserReleaseYear',
      ),
      5 => 
      array (
        'key' => 'device.browserpreviewyear',
        'name' => 'device.BrowserPreviewYear',
        'type' => 'int',
        'elementKey' => 'device',
        'propertyName' => 'BrowserPreviewYear',
      ),
      6 => 
      array (
        'key' => 'device.browserpreviewage',
        'name' => 'device.BrowserPreviewAge',
        'type' => 'int',
        'elementKey' => 'device',
        'propertyName' => 'BrowserPreviewAge',
      ),
      7 => 
      array (
        'key' => 'device.browserreleaseage',
        'name' => 'device.BrowserReleaseAge',
        'type' => 'int',
        'elementKey' => 'device',
        'propertyName' => 'BrowserReleaseAge',
      ),
      8 => 
      array (
        'key' => 'ip.humanprobability',
        'name' => 'ip.HumanProbability',
        'type' => 'int',
        'elementKey' => 'ip',
        'propertyName' => 'HumanProbability',
      ),
      9 => 
      array (
        'key' => 'ip.connectiontype',
        'name' => 'ip.ConnectionType',
        'type' => 'string',
        'elementKey' => 'ip',
        'propertyName' => 'ConnectionType',
      ),
    ),
    'checks' => 
    array (
      0 => 
      array (
        'name' => 'IsCrawler',
        'condition' => 
        array (
          'kind' => 'compare',
          'slot' => 0,
          'propertyName' => 'device.IsCrawler',
          'op' => 'Eq',
          'operand' => true,
          'value' => true,
          'type' => 'bool',
        ),
      ),
      1 => 
      array (
        'name' => 'HasWebDriver',
        'condition' => 
        array (
          'kind' => 'compare',
          'slot' => 1,
          'propertyName' => 'device.HasWebDriver',
          'op' => 'Eq',
          'operand' => true,
          'value' => true,
          'type' => 'bool',
        ),
      ),
      2 => 
      array (
        'name' => 'IsHeadless',
        'condition' => 
        array (
          'kind' => 'compare',
          'slot' => 2,
          'propertyName' => 'device.IsHeadless',
          'op' => 'Eq',
          'operand' => true,
          'value' => true,
          'type' => 'bool',
        ),
      ),
      3 => 
      array (
        'name' => 'WindowInView',
        'condition' => 
        array (
          'kind' => 'compare',
          'slot' => 3,
          'propertyName' => 'device.IsVisible',
          'op' => 'Eq',
          'operand' => true,
          'value' => true,
          'type' => 'bool',
        ),
      ),
      4 => 
      array (
        'name' => 'PreviewIsFresh',
        'condition' => 
        array (
          'kind' => 'all',
          'items' => 
          array (
            0 => 
            array (
              'kind' => 'compare',
              'slot' => 4,
              'propertyName' => 'device.BrowserReleaseYear',
              'op' => 'Le',
              'operand' => 0,
              'value' => 0,
              'type' => 'int',
            ),
            1 => 
            array (
              'kind' => 'compare',
              'slot' => 5,
              'propertyName' => 'device.BrowserPreviewYear',
              'op' => 'Gt',
              'operand' => 0,
              'value' => 0,
              'type' => 'int',
            ),
            2 => 
            array (
              'kind' => 'compare',
              'slot' => 6,
              'propertyName' => 'device.BrowserPreviewAge',
              'op' => 'Le',
              'operand' => 3,
              'value' => 3,
              'type' => 'int',
            ),
          ),
        ),
      ),
      5 => 
      array (
        'name' => 'PreviewIsCurrent',
        'condition' => 
        array (
          'kind' => 'all',
          'items' => 
          array (
            0 => 
            array (
              'kind' => 'compare',
              'slot' => 4,
              'propertyName' => 'device.BrowserReleaseYear',
              'op' => 'Le',
              'operand' => 0,
              'value' => 0,
              'type' => 'int',
            ),
            1 => 
            array (
              'kind' => 'compare',
              'slot' => 5,
              'propertyName' => 'device.BrowserPreviewYear',
              'op' => 'Gt',
              'operand' => 0,
              'value' => 0,
              'type' => 'int',
            ),
            2 => 
            array (
              'kind' => 'compare',
              'slot' => 6,
              'propertyName' => 'device.BrowserPreviewAge',
              'op' => 'Lt',
              'operand' => 24,
              'value' => 24,
              'type' => 'int',
            ),
          ),
        ),
      ),
      6 => 
      array (
        'name' => 'BrowserIsCurrent',
        'condition' => 
        array (
          'kind' => 'any',
          'items' => 
          array (
            0 => 
            array (
              'kind' => 'all',
              'items' => 
              array (
                0 => 
                array (
                  'kind' => 'compare',
                  'slot' => 4,
                  'propertyName' => 'device.BrowserReleaseYear',
                  'op' => 'Gt',
                  'operand' => 0,
                  'value' => 0,
                  'type' => 'int',
                ),
                1 => 
                array (
                  'kind' => 'compare',
                  'slot' => 7,
                  'propertyName' => 'device.BrowserReleaseAge',
                  'op' => 'Lt',
                  'operand' => 24,
                  'value' => 24,
                  'type' => 'int',
                ),
              ),
            ),
            1 => 
            array (
              'kind' => 'check',
              'name' => 'PreviewIsCurrent',
              'index' => 5,
            ),
          ),
        ),
      ),
      7 => 
      array (
        'name' => 'BrowserIsFresh',
        'condition' => 
        array (
          'kind' => 'any',
          'items' => 
          array (
            0 => 
            array (
              'kind' => 'all',
              'items' => 
              array (
                0 => 
                array (
                  'kind' => 'compare',
                  'slot' => 4,
                  'propertyName' => 'device.BrowserReleaseYear',
                  'op' => 'Gt',
                  'operand' => 0,
                  'value' => 0,
                  'type' => 'int',
                ),
                1 => 
                array (
                  'kind' => 'compare',
                  'slot' => 7,
                  'propertyName' => 'device.BrowserReleaseAge',
                  'op' => 'Le',
                  'operand' => 3,
                  'value' => 3,
                  'type' => 'int',
                ),
              ),
            ),
            1 => 
            array (
              'kind' => 'check',
              'name' => 'PreviewIsFresh',
              'index' => 4,
            ),
          ),
        ),
      ),
      8 => 
      array (
        'name' => 'AddressNotAgainstHuman',
        'condition' => 
        array (
          'kind' => 'any',
          'items' => 
          array (
            0 => 
            array (
              'kind' => 'compare',
              'slot' => 8,
              'propertyName' => 'ip.HumanProbability',
              'op' => 'Ge',
              'operand' => 7,
              'value' => 7,
              'type' => 'int',
            ),
            1 => 
            array (
              'kind' => 'compare',
              'slot' => 8,
              'propertyName' => 'ip.HumanProbability',
              'op' => 'Lt',
              'operand' => 0,
              'value' => 0,
              'type' => 'int',
            ),
          ),
        ),
      ),
      9 => 
      array (
        'name' => 'ConnectionCarriesPeople',
        'condition' => 
        array (
          'kind' => 'compare',
          'slot' => 9,
          'propertyName' => 'ip.ConnectionType',
          'op' => 'In',
          'operand' => 
          array (
            0 => 'Broadband',
            1 => 'Cellular',
          ),
          'value' => 
          array (
            0 => 'Broadband',
            1 => 'Cellular',
          ),
          'type' => 'string',
        ),
      ),
    ),
    'rules' => 
    array (
      0 => 
      array (
        'when' => 
        array (
          'kind' => 'check',
          'name' => 'IsCrawler',
          'index' => 0,
        ),
        'value' => 'Low',
      ),
      1 => 
      array (
        'when' => 
        array (
          'kind' => 'check',
          'name' => 'HasWebDriver',
          'index' => 1,
        ),
        'value' => 'Low',
      ),
      2 => 
      array (
        'when' => 
        array (
          'kind' => 'check',
          'name' => 'IsHeadless',
          'index' => 2,
        ),
        'value' => 'Low',
      ),
      3 => 
      array (
        'when' => 
        array (
          'kind' => 'aggregate',
          'agg' => 'Failed',
          'group' => 
          array (
            0 => 3,
            1 => 7,
            2 => 6,
            3 => 8,
            4 => 9,
          ),
          'op' => 'Eq',
          'operand' => 0,
          'value' => 0,
        ),
        'value' => 'High',
      ),
      4 => 
      array (
        'when' => 
        array (
          'kind' => 'aggregate',
          'agg' => 'Failed',
          'group' => 
          array (
            0 => 3,
            1 => 6,
            2 => 8,
            3 => 9,
          ),
          'op' => 'Le',
          'operand' => 1,
          'value' => 1,
        ),
        'value' => 'Medium',
      ),
      5 => 
      array (
        'when' => NULL,
        'value' => 'Low',
      ),
    ),
  ),
);
