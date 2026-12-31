<?php declare(strict_types=1);

/**
 * The countries indexed by their ISO code, with their states indexed by short code.
 */
return [
    'DE' => [
        'position' => 1,
        'active' => 1,
        'iso3' => 'DEU',
        'display_state_in_registration' => 1,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'DE\\d{9}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Germany',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Deutschland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
        'states' => [
            'DE-BB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Brandenburg',
                    ],
                    'de-DE' => [
                        'name' => 'Brandenburg',
                    ],
                ],
            ],
            'DE-BE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Berlin',
                    ],
                    'de-DE' => [
                        'name' => 'Berlin',
                    ],
                ],
            ],
            'DE-BW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Baden-Württemberg',
                    ],
                    'de-DE' => [
                        'name' => 'Baden-Württemberg',
                    ],
                ],
            ],
            'DE-BY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bavaria',
                    ],
                    'de-DE' => [
                        'name' => 'Bayern',
                    ],
                ],
            ],
            'DE-HB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bremen',
                    ],
                    'de-DE' => [
                        'name' => 'Bremen',
                    ],
                ],
            ],
            'DE-HE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hesse',
                    ],
                    'de-DE' => [
                        'name' => 'Hessen',
                    ],
                ],
            ],
            'DE-HH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hamburg',
                    ],
                    'de-DE' => [
                        'name' => 'Hamburg',
                    ],
                ],
            ],
            'DE-MV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Mecklenburg-Western Pomerania',
                    ],
                    'de-DE' => [
                        'name' => 'Mecklenburg-Vorpommern',
                    ],
                ],
            ],
            'DE-NI' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Lower Saxony',
                    ],
                    'de-DE' => [
                        'name' => 'Niedersachsen',
                    ],
                ],
            ],
            'DE-NW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Rhine-Westphalia',
                    ],
                    'de-DE' => [
                        'name' => 'Nordrhein-Westfalen',
                    ],
                ],
            ],
            'DE-RP' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Rhineland-Palatinate',
                    ],
                    'de-DE' => [
                        'name' => 'Rheinland-Pfalz',
                    ],
                ],
            ],
            'DE-SH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Schleswig-Holstein',
                    ],
                    'de-DE' => [
                        'name' => 'Schleswig-Holstein',
                    ],
                ],
            ],
            'DE-SL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Saarland',
                    ],
                    'de-DE' => [
                        'name' => 'Saarland',
                    ],
                ],
            ],
            'DE-SN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Saxony',
                    ],
                    'de-DE' => [
                        'name' => 'Sachsen',
                    ],
                ],
            ],
            'DE-ST' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Saxony-Anhalt',
                    ],
                    'de-DE' => [
                        'name' => 'Sachsen-Anhalt',
                    ],
                ],
            ],
            'DE-TH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Thuringia',
                    ],
                    'de-DE' => [
                        'name' => 'Thüringen',
                    ],
                ],
            ],
        ],
    ],
    'GB' => [
        'position' => 5,
        'active' => 1,
        'iso3' => 'GBR',
        'display_state_in_registration' => 1,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => '(GB)?([0-9]{9}([0-9]{3})?|[A-Z]{2}[0-9]{3})',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '^GIR ?0AA$|^(?:(?:AB|AL|B|BA|BB|BD|BH|BL|BN|BR|BS|BT|BX|CA|CB|CF|CH|CM|CO|CR|CT|CV|CW|DA|DD|DE|DG|DH|DL|DN|DT|DY|E|EC|EH|EN|EX|FK|FY|G|GL|GY|GU|HA|HD|HG|HP|HR|HS|HU|HX|IG|IM|IP|IV|JE|KA|KT|KW|KY|L|LA|LD|LE|LL|LN|LS|LU|M|ME|MK|ML|N|NE|NG|NN|NP|NR|NW|OL|OX|PA|PE|PH|PL|PO|PR|RG|RH|RM|S|SA|SE|SG|SK|SL|SM|SN|SO|SP|SR|SS|ST|SW|SY|TA|TD|TF|TN|TQ|TR|TS|TW|UB|W|WA|WC|WD|WF|WN|WR|WS|WV|YO|ZE)(?:\\d[\\dA-Z]? ?\\d[ABD-HJLN-UW-Z]{2}))$|^BFPO ?\\d{1,4}$',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'United Kingdom',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Vereinigtes Königreich',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
        'states' => [
            'GB-ABC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Armagh, Banbridge and Craigavon',
                    ],
                ],
            ],
            'GB-ABD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Aberdeenshire',
                    ],
                ],
            ],
            'GB-ABE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Aberdeen City',
                    ],
                ],
            ],
            'GB-AGB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Argyll and Bute',
                    ],
                ],
            ],
            'GB-AGY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Isle of Anglesey',
                    ],
                ],
            ],
            'GB-AND' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Ards and North Down',
                    ],
                ],
            ],
            'GB-ANN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Antrim and Newtownabbey',
                    ],
                ],
            ],
            'GB-ANS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Angus',
                    ],
                ],
            ],
            'GB-BAS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bath and North East Somerset',
                    ],
                ],
            ],
            'GB-BBD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Blackburn with Darwen',
                    ],
                ],
            ],
            'GB-BDF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bedford',
                    ],
                ],
            ],
            'GB-BDG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Barking and Dagenham',
                    ],
                ],
            ],
            'GB-BEN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Brent',
                    ],
                ],
            ],
            'GB-BEX' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bexley',
                    ],
                ],
            ],
            'GB-BFS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Belfast',
                    ],
                ],
            ],
            'GB-BGE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bridgend',
                    ],
                ],
            ],
            'GB-BGW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Blaenau Gwent',
                    ],
                ],
            ],
            'GB-BIR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Birmingham',
                    ],
                ],
            ],
            'GB-BKM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Buckinghamshire',
                    ],
                ],
            ],
            'GB-BMH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bournemouth',
                    ],
                ],
            ],
            'GB-BNE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Barnet',
                    ],
                ],
            ],
            'GB-BNH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Brighton and Hove',
                    ],
                ],
            ],
            'GB-BNS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Barnsley',
                    ],
                ],
            ],
            'GB-BOL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bolton',
                    ],
                ],
            ],
            'GB-BPL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Blackpool',
                    ],
                ],
            ],
            'GB-BRC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bracknell Forest',
                    ],
                ],
            ],
            'GB-BRD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bradford',
                    ],
                ],
            ],
            'GB-BRY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bromley',
                    ],
                ],
            ],
            'GB-BST' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bristol, City of',
                    ],
                ],
            ],
            'GB-BUR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Bury',
                    ],
                ],
            ],
            'GB-CAM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Cambridgeshire',
                    ],
                ],
            ],
            'GB-CAY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Caerphilly',
                    ],
                ],
            ],
            'GB-CBF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Central Bedfordshire',
                    ],
                ],
            ],
            'GB-CCG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Causeway Coast and Glens',
                    ],
                ],
            ],
            'GB-CGN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Ceredigion',
                    ],
                ],
            ],
            'GB-CHE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Cheshire East',
                    ],
                ],
            ],
            'GB-CHW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Cheshire West and Chester',
                    ],
                ],
            ],
            'GB-CLD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Calderdale',
                    ],
                ],
            ],
            'GB-CLK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Clackmannanshire',
                    ],
                ],
            ],
            'GB-CMA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Cumbria',
                    ],
                ],
            ],
            'GB-CMD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Camden',
                    ],
                ],
            ],
            'GB-CMN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Carmarthenshire',
                    ],
                ],
            ],
            'GB-CON' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Cornwall',
                    ],
                ],
            ],
            'GB-COV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Coventry',
                    ],
                ],
            ],
            'GB-CRF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Cardiff',
                    ],
                ],
            ],
            'GB-CRY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Croydon',
                    ],
                ],
            ],
            'GB-CWY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Conwy',
                    ],
                ],
            ],
            'GB-DAL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Darlington',
                    ],
                ],
            ],
            'GB-DBY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Derbyshire',
                    ],
                ],
            ],
            'GB-DEN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Denbighshire',
                    ],
                ],
            ],
            'GB-DER' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Derby',
                    ],
                ],
            ],
            'GB-DEV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Devon',
                    ],
                ],
            ],
            'GB-DGY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Dumfries and Galloway',
                    ],
                ],
            ],
            'GB-DNC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Doncaster',
                    ],
                ],
            ],
            'GB-DND' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Dundee City',
                    ],
                ],
            ],
            'GB-DOR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Dorset',
                    ],
                ],
            ],
            'GB-DRS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Derry and Strabane',
                    ],
                ],
            ],
            'GB-DUD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Dudley',
                    ],
                ],
            ],
            'GB-DUR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Durham County',
                    ],
                ],
            ],
            'GB-EAL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Ealing',
                    ],
                ],
            ],
            'GB-EAW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'England and Wales',
                    ],
                ],
            ],
            'GB-EAY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'East Ayrshire',
                    ],
                ],
            ],
            'GB-EDH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Edinburgh, City of',
                    ],
                ],
            ],
            'GB-EDU' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'East Dunbartonshire',
                    ],
                ],
            ],
            'GB-ELN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'East Lothian',
                    ],
                ],
            ],
            'GB-ELS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Eilean Siar',
                    ],
                ],
            ],
            'GB-ENF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Enfield',
                    ],
                ],
            ],
            'GB-ENG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'England',
                    ],
                ],
            ],
            'GB-ERW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'East Renfrewshire',
                    ],
                ],
            ],
            'GB-ERY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'East Riding of Yorkshire',
                    ],
                ],
            ],
            'GB-ESS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Essex',
                    ],
                ],
            ],
            'GB-ESX' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'East Sussex',
                    ],
                ],
            ],
            'GB-FAL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Falkirk',
                    ],
                ],
            ],
            'GB-FIF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Fife',
                    ],
                ],
            ],
            'GB-FLN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Flintshire',
                    ],
                ],
            ],
            'GB-FMO' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Fermanagh and Omagh',
                    ],
                ],
            ],
            'GB-GAT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Gateshead',
                    ],
                ],
            ],
            'GB-GBN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Great Britain',
                    ],
                ],
            ],
            'GB-GLG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Glasgow City',
                    ],
                ],
            ],
            'GB-GLS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Gloucestershire',
                    ],
                ],
            ],
            'GB-GRE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Greenwich',
                    ],
                ],
            ],
            'GB-GWN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Gwynedd',
                    ],
                ],
            ],
            'GB-HAL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Halton',
                    ],
                ],
            ],
            'GB-HAM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hampshire',
                    ],
                ],
            ],
            'GB-HAV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Havering',
                    ],
                ],
            ],
            'GB-HCK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hackney',
                    ],
                ],
            ],
            'GB-HEF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Herefordshire',
                    ],
                ],
            ],
            'GB-HIL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hillingdon',
                    ],
                ],
            ],
            'GB-HLD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Highland',
                    ],
                ],
            ],
            'GB-HMF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hammersmith and Fulham',
                    ],
                ],
            ],
            'GB-HNS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hounslow',
                    ],
                ],
            ],
            'GB-HPL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hartlepool',
                    ],
                ],
            ],
            'GB-HRT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hertfordshire',
                    ],
                ],
            ],
            'GB-HRW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Harrow',
                    ],
                ],
            ],
            'GB-HRY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Haringey',
                    ],
                ],
            ],
            'GB-IOS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Isles of Scilly',
                    ],
                ],
            ],
            'GB-IOW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Isle of Wight',
                    ],
                ],
            ],
            'GB-ISL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Islington',
                    ],
                ],
            ],
            'GB-IVC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Inverclyde',
                    ],
                ],
            ],
            'GB-KEC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kensington and Chelsea',
                    ],
                ],
            ],
            'GB-KEN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kent',
                    ],
                ],
            ],
            'GB-KHL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kingston upon Hull',
                    ],
                ],
            ],
            'GB-KIR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kirklees',
                    ],
                ],
            ],
            'GB-KTT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kingston upon Thames',
                    ],
                ],
            ],
            'GB-KWL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Knowsley',
                    ],
                ],
            ],
            'GB-LAN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Lancashire',
                    ],
                ],
            ],
            'GB-LBC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Lisburn and Castlereagh',
                    ],
                ],
            ],
            'GB-LBH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Lambeth',
                    ],
                ],
            ],
            'GB-LCE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Leicester',
                    ],
                ],
            ],
            'GB-LDS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Leeds',
                    ],
                ],
            ],
            'GB-LEC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Leicestershire',
                    ],
                ],
            ],
            'GB-LEW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Lewisham',
                    ],
                ],
            ],
            'GB-LIN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Lincolnshire',
                    ],
                ],
            ],
            'GB-LIV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Liverpool',
                    ],
                ],
            ],
            'GB-LND' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'London, City of',
                    ],
                ],
            ],
            'GB-LUT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Luton',
                    ],
                ],
            ],
            'GB-MAN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Manchester',
                    ],
                ],
            ],
            'GB-MDB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Middlesbrough',
                    ],
                ],
            ],
            'GB-MDW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Medway',
                    ],
                ],
            ],
            'GB-MEA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Mid and East Antrim',
                    ],
                ],
            ],
            'GB-MIK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Milton Keynes',
                    ],
                ],
            ],
            'GB-MLN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Midlothian',
                    ],
                ],
            ],
            'GB-MON' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Monmouthshire',
                    ],
                ],
            ],
            'GB-MRT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Merton',
                    ],
                ],
            ],
            'GB-MRY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Moray',
                    ],
                ],
            ],
            'GB-MTY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Merthyr Tydfil',
                    ],
                ],
            ],
            'GB-MUL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Mid Ulster',
                    ],
                ],
            ],
            'GB-NAY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Ayrshire',
                    ],
                ],
            ],
            'GB-NBL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Northumberland',
                    ],
                ],
            ],
            'GB-NEL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North East Lincolnshire',
                    ],
                ],
            ],
            'GB-NET' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Newcastle upon Tyne',
                    ],
                ],
            ],
            'GB-NFK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Norfolk',
                    ],
                ],
            ],
            'GB-NGM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Nottingham',
                    ],
                ],
            ],
            'GB-NIR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Northern Ireland',
                    ],
                ],
            ],
            'GB-NLK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Lanarkshire',
                    ],
                ],
            ],
            'GB-NLN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Lincolnshire',
                    ],
                ],
            ],
            'GB-NMD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Newry, Mourne and Down',
                    ],
                ],
            ],
            'GB-NSM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Somerset',
                    ],
                ],
            ],
            'GB-NTH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Northamptonshire',
                    ],
                ],
            ],
            'GB-NTL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Neath Port Talbot',
                    ],
                ],
            ],
            'GB-NTT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Nottinghamshire',
                    ],
                ],
            ],
            'GB-NTY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Tyneside',
                    ],
                ],
            ],
            'GB-NWM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Newham',
                    ],
                ],
            ],
            'GB-NWP' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Newport',
                    ],
                ],
            ],
            'GB-NYK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Yorkshire',
                    ],
                ],
            ],
            'GB-OLD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Oldham',
                    ],
                ],
            ],
            'GB-ORK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Orkney Islands',
                    ],
                ],
            ],
            'GB-OXF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Oxfordshire',
                    ],
                ],
            ],
            'GB-PEM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Pembrokeshire',
                    ],
                ],
            ],
            'GB-PKN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Perth and Kinross',
                    ],
                ],
            ],
            'GB-PLY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Plymouth',
                    ],
                ],
            ],
            'GB-POL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Poole',
                    ],
                ],
            ],
            'GB-POR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Portsmouth',
                    ],
                ],
            ],
            'GB-POW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Powys',
                    ],
                ],
            ],
            'GB-PTE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Peterborough',
                    ],
                ],
            ],
            'GB-RCC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Redcar and Cleveland',
                    ],
                ],
            ],
            'GB-RCH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Rochdale',
                    ],
                ],
            ],
            'GB-RCT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Rhondda, Cynon, Taff',
                    ],
                ],
            ],
            'GB-RDB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Redbridge',
                    ],
                ],
            ],
            'GB-RDG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Reading',
                    ],
                ],
            ],
            'GB-RFW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Renfrewshire',
                    ],
                ],
            ],
            'GB-RIC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Richmond upon Thames',
                    ],
                ],
            ],
            'GB-ROT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Rotherham',
                    ],
                ],
            ],
            'GB-RUT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Rutland',
                    ],
                ],
            ],
            'GB-SAW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Sandwell',
                    ],
                ],
            ],
            'GB-SAY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'South Ayrshire',
                    ],
                ],
            ],
            'GB-SCB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Scottish Borders, The',
                    ],
                ],
            ],
            'GB-SCT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Scotland',
                    ],
                ],
            ],
            'GB-SFK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Suffolk',
                    ],
                ],
            ],
            'GB-SFT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Sefton',
                    ],
                ],
            ],
            'GB-SGC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'South Gloucestershire',
                    ],
                ],
            ],
            'GB-SHF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Sheffield',
                    ],
                ],
            ],
            'GB-SHN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'St. Helens',
                    ],
                ],
            ],
            'GB-SHR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Shropshire',
                    ],
                ],
            ],
            'GB-SKP' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Stockport',
                    ],
                ],
            ],
            'GB-SLF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Salford',
                    ],
                ],
            ],
            'GB-SLG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Slough',
                    ],
                ],
            ],
            'GB-SLK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'South Lanarkshire',
                    ],
                ],
            ],
            'GB-SND' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Sunderland',
                    ],
                ],
            ],
            'GB-SOL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Solihull',
                    ],
                ],
            ],
            'GB-SOM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Somerset',
                    ],
                ],
            ],
            'GB-SOS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Southend-on-Sea',
                    ],
                ],
            ],
            'GB-SRY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Surrey',
                    ],
                ],
            ],
            'GB-STE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Stoke-on-Trent',
                    ],
                ],
            ],
            'GB-STG' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Stirling',
                    ],
                ],
            ],
            'GB-STH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Southampton',
                    ],
                ],
            ],
            'GB-STN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Sutton',
                    ],
                ],
            ],
            'GB-STS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Staffordshire',
                    ],
                ],
            ],
            'GB-STT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Stockton-on-Tees',
                    ],
                ],
            ],
            'GB-STY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'South Tyneside',
                    ],
                ],
            ],
            'GB-SWA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Swansea',
                    ],
                ],
            ],
            'GB-SWD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Swindon',
                    ],
                ],
            ],
            'GB-SWK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Southwark',
                    ],
                ],
            ],
            'GB-TAM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Tameside',
                    ],
                ],
            ],
            'GB-TFW' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Telford and Wrekin',
                    ],
                ],
            ],
            'GB-THR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Thurrock',
                    ],
                ],
            ],
            'GB-TOB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Torbay',
                    ],
                ],
            ],
            'GB-TOF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Torfaen',
                    ],
                ],
            ],
            'GB-TRF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Trafford',
                    ],
                ],
            ],
            'GB-TWH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Tower Hamlets',
                    ],
                ],
            ],
            'GB-UKM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'United Kingdom',
                    ],
                ],
            ],
            'GB-VGL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Vale of Glamorgan, The',
                    ],
                ],
            ],
            'GB-WAR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Warwickshire',
                    ],
                ],
            ],
            'GB-WBK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'West Berkshire',
                    ],
                ],
            ],
            'GB-WDU' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'West Dunbartonshire',
                    ],
                ],
            ],
            'GB-WFT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Waltham Forest',
                    ],
                ],
            ],
            'GB-WGN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wigan',
                    ],
                ],
            ],
            'GB-WIL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wiltshire',
                    ],
                ],
            ],
            'GB-WKF' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wakefield',
                    ],
                ],
            ],
            'GB-WLL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Walsall',
                    ],
                ],
            ],
            'GB-WLN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'West Lothian',
                    ],
                ],
            ],
            'GB-WLS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wales',
                    ],
                ],
            ],
            'GB-WLV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wolverhampton',
                    ],
                ],
            ],
            'GB-WND' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wandsworth',
                    ],
                ],
            ],
            'GB-WNM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Windsor and Maidenhead',
                    ],
                ],
            ],
            'GB-WOK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wokingham',
                    ],
                ],
            ],
            'GB-WOR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Worcestershire',
                    ],
                ],
            ],
            'GB-WRL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wirral',
                    ],
                ],
            ],
            'GB-WRT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Warrington',
                    ],
                ],
            ],
            'GB-WRX' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wrexham',
                    ],
                ],
            ],
            'GB-WSM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Westminster',
                    ],
                ],
            ],
            'GB-WSX' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'West Sussex',
                    ],
                ],
            ],
            'GB-YOR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'York',
                    ],
                ],
            ],
            'GB-ZET' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Shetland Islands',
                    ],
                ],
            ],
        ],
    ],
    'AD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AND',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'AD[1-7]0\\d',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Andorra',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Andorra',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ARE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Arab Emirates',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Arabische Emirate',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AFG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Afghanistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Afghanistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ATG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Antigua and Barbuda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Antigua und Barbuda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AIA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:AI-)?2640',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Anguilla',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Anguilla',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ALB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Albania',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Albanien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ARM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:37)?\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Armenia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Armenien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AGO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Angola',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Angola',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AQ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ATA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Antarctica',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Antarktika',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ARG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '((?:[A-HJ-NP-Z])?\\d{4})([A-Z]{3})?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Argentina',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Argentinien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ASM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(96799)(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'American Samoa',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Amerikanisch-Samoa',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AUT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'ATU\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Austria',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Österreich',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AUS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Australia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Australien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ABW',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Aruba',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Aruba',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AX' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ALA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '22\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Åland Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Åland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'AZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'AZE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Azerbaijan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Aserbaidschan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BIH',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bosnia and Herzegovina',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bosnien und Herzegowina',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BB' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BRB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'BB\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Barbados',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Barbados',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BGD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bangladesh',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bangladesch',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BEL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'BE\\d{10}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Belgium',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Belgien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BFA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Burkina Faso',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Burkina Faso',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BGR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'BG\\d{9,10}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Bulgaria',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bulgarien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BHR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:\\d|1[0-2])\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bahrain',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bahrain',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BDI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Burundi',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Burundi',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BJ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BEN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Benin',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Benin',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BLM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78][01]\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Barthélemy',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Saint-Barthélemy',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BMU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[A-Z]{2} ?[A-Z0-9]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bermuda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bermuda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BRN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[A-Z]{2} ?\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Brunei Darussalam',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Brunei',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BOL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bolivia (Plurinational State of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bolivien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BQ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BES',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bonaire, Sint Eustatius and Saba',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bonaire, Sint Eustatius und Saba',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BRA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}-?\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Brazil',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Brasilien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BHS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bahamas',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bahamas',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BTN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bhutan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bhutan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BV' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BVT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Bouvet Island',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Bouvetinsel',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BWA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Botswana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Botswana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BLR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Belarus',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Weißrussland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'BZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'BLZ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Belize',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Belize',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CAN',
        'display_state_in_registration' => 1,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[ABCEGHJKLMNPRSTVXY]\\d[ABCEGHJ-NPRSTV-Z] ?\\d[ABCEGHJ-NPRSTV-Z]\\d',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Canada',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kanada',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
        'states' => [
            'CA-AB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Alberta',
                    ],
                    'de-DE' => [
                        'name' => 'Alberta',
                    ],
                ],
            ],
            'CA-BC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'British Columbia',
                    ],
                    'de-DE' => [
                        'name' => 'British Columbia',
                    ],
                ],
            ],
            'CA-MB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Manitoba',
                    ],
                    'de-DE' => [
                        'name' => 'Manitoba',
                    ],
                ],
            ],
            'CA-NB' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'New Brunswick',
                    ],
                    'de-DE' => [
                        'name' => 'New Brunswick',
                    ],
                ],
            ],
            'CA-NL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Newfoundland and Labrador',
                    ],
                    'de-DE' => [
                        'name' => 'Neufundland und Labrador',
                    ],
                ],
            ],
            'CA-NS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Nova Scotia',
                    ],
                    'de-DE' => [
                        'name' => 'Nova Scotia',
                    ],
                ],
            ],
            'CA-NT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Northwest Territories',
                    ],
                    'de-DE' => [
                        'name' => 'Nordwest-Territorien',
                    ],
                ],
            ],
            'CA-NU' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Nunavut',
                    ],
                    'de-DE' => [
                        'name' => 'Nunavut',
                    ],
                ],
            ],
            'CA-ON' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Ontario',
                    ],
                    'de-DE' => [
                        'name' => 'Ontario',
                    ],
                ],
            ],
            'CA-PE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Prince Edward Island',
                    ],
                    'de-DE' => [
                        'name' => 'Prince Edward Island',
                    ],
                ],
            ],
            'CA-QC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Quebec',
                    ],
                    'de-DE' => [
                        'name' => 'Québec',
                    ],
                ],
            ],
            'CA-SK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Saskatchewan',
                    ],
                    'de-DE' => [
                        'name' => 'Saskatchewan',
                    ],
                ],
            ],
            'CA-YT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Yukon',
                    ],
                    'de-DE' => [
                        'name' => 'Yukon',
                    ],
                ],
            ],
        ],
    ],
    'CC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CCK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '6799',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cocos (Keeling) Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kokosinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'COD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[Cc][Dd]',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Congo (Democratic Republic of the)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kongo (Dem. Rep.)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CAF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Central African Republic',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Zentralafrikanische Republik',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'COG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Congo',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kongo',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CHE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 1,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[1-9]\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Switzerland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Schweiz',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CIV',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Côte d\'Ivoire',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Elfenbeinküste',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'COK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cook Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Cookinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CHL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{7}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Chile',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Chile',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CMR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cameroon',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kamerun',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CHN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'China',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'China',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'COL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Colombia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kolumbien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CRI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4,5}|\\d{3}-\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Costa Rica',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Costa Rica',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CUB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cuba',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kuba',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CV' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CPV',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cabo Verde',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kap Verde',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CUW',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Curaçao',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Curaçao',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CX' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CXR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '6798',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Christmas Island',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Weihnachtsinsel',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CYP',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'CY\\d{8}[A-Z]',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Cyprus',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Zypern',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'CZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CZE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'CZ\\d{8,10}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3} ?\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Czech Republic',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tschechische Republik',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'DJ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'DJI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Djibouti',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Dschibuti',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'DK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'DNK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'DK\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Denmark',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Dänemark',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'DM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'DMA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Dominica',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Dominica',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'DO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'DOM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Dominican Republic',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Dominikanische Republik',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'DZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'DZA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Algeria',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Algerien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'EC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ECU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Ecuador',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Ecuador',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'EE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'EST',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'EE\\d{9}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Estonia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Estland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'EG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'EGY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Egypt',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Ägypten',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'EH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ESH',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Western Sahara',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Westsahara',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ER' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ERI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Eritrea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Eritrea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ES' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ESP',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'ES[A-Z]\\d{7}[A-Z]$|^ES[A-Z][0-9]{7}[0-9A-Z]$|^ES[0-9]{8}[A-Z]',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '^([0-4]\\d{4}|5[0-2]\\d{3})$',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Spain',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Spanien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ET' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ETH',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Ethiopia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Äthiopien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'FI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'FIN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'FI\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Finland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Finnland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'FJ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'FJI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Fiji',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Fidschi',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'FK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'FLK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[Ff][Ii][Qq]{2}\\s{0,1}[1][Zz]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Falkland Islands (Malvinas)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Falklandinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'FM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'FSM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(9694[1-4])(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Micronesia (Federated States of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mikronesien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'FO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'FRO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Faroe Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Färöer-Inseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'FR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'FRA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'FR[A-HJ-NP-Z0-9]{2}\\d{9}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{1}(?:A|B|\\d{1}) ?\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'France',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Frankreich',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GAB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{2}\\s[a-zA-Z-_ ]\\s\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Gabon',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Gabun',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GRD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Grenada',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Grenada',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GEO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Georgia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Georgien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GUF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78]3\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'French Guiana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Französisch Guyana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GGY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'GY\\d[\\dA-Z]? ?\\d[ABD-HJLN-UW-Z]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guernsey',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guernsey',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GHA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Ghana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Ghana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GIB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[Gg][Xx][1]{2}\\s{0,1}[1][Aa]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Gibraltar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Gibraltar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GRL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '39\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Greenland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Grönland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GMB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Gambia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Gambia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GIN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guinea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guinea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GP' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GLP',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78][01]\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guadeloupe',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guadeloupe',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GQ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GNQ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Equatorial Guinea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Äquatorial-Guinea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GRC',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => '(EL|GR)\\d{9}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3} ?\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Greece',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Griechenland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SGS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[Ss][Ii][Qq]{2}\\s{0,1}[1][Zz]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'South Georgia and the South Sandwich Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Südgeorgien und die Südlichen Sandwichinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GTM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guatemala',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guatemala',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GUM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(969(?:[12]\\d|3[12]))(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guam',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guam',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GNB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guinea-Bissau',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guinea-Bissau',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'GY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'GUY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Guyana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Guyana',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'HK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'HKG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '999077',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Hong Kong',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Hong Kong',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'HM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'HMD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Heard Island and McDonald Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Heard und die McDonaldinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'HN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'HND',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Honduras',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Honduras',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'HR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'HRV',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'HR\\d{11}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Croatia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kroatien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'HT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'HTI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Haiti',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Haiti',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'HU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'HUN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'HU\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Hungary',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Ungarn',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ID' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IDN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Indonesia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Indonesien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IRL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'IE(\\d{7}[A-Z]{1,2}|(\\d{1}[A-Z]{1}\\d{5}[A-Z]{1}))',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[\\dA-Z]{3}( ?[\\dA-Z]{4})?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Ireland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Irland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ISR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}(?:\\d{2})?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Israel',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Israel',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IMN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'IM\\d[\\dA-Z]? ?\\d[ABD-HJLN-UW-Z]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Isle of Man',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Insel Man',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IND',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'India',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Indien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IOT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[Bb]{2}[Nn][Dd]\\s{0,1}[1][Zz]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'British Indian Ocean Territory',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Britisches Territorium im Indischen Ozean',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IQ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IRQ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Iraq',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Irak',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'IRN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}-?\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Iran (Islamic Republic of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Iran',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ISL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Iceland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Island',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'IT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ITA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'IT\\d{11}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Italy',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Italien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'JE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'JEY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'JE\\d[\\dA-Z]? ?\\d[ABD-HJLN-UW-Z]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Jersey',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Jersey',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'JM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'JAM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[a-zA-Z]{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Jamaica',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Jamaika',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'JO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'JOR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Jordan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Jordanien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'JP' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'JPN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}-?\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Japan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Japan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KEN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Kenya',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kenia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KGZ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Kyrgyzstan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kirgisistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KHM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5,6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cambodia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kambodscha',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KIR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Kiribati',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kiribati',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'COM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Comoros',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Union der Komoren',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KNA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Kitts and Nevis',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'St. Kitts und Nevis',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KP' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PRK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Korea (Democratic People\'s Republic of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Nordkorea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KOR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}(?:\\d{2}|-\\d{3})',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Korea (Republic of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Südkorea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KWT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Kuwait',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kuwait',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'CYM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'KY\\d-\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Cayman Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kaimaninseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'KZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KAZ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Kazakhstan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kasachstan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LAO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Lao People\'s Democratic Republic',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Laos',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LB' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LBN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:\\d{4})(?: ?(?:\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Lebanon',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Libanon',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LCA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Lucia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Saint Lucia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LIE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '948[5-9]|949[0-7]',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Liechtenstein',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Liechtenstein',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LKA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Sri Lanka',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Sri Lanka',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LBR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Liberia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Liberia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LSO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Lesotho',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Lesotho',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LTU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'LT(\\d{12}|\\d{9})',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(LT-)?\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Lithuania',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Litauen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LUX',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'LU\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Luxembourg',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Luxemburg',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LV' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LVA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'LV\\d{11}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(LV-)?\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Latvia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Lettland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'LY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'LBY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Libya',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Libyen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MAR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Morocco',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Marokko',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MCO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '980\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Monaco',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Monaco',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MDA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Moldova (Republic of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Moldawie',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ME' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MNE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '8\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Montenegro',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Montenegro',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MAF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78][01]\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Martin (French part)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Saint Martin',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MDG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Madagascar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Madagaskar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MHL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(969[67]\\d)(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Marshall Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Marshallinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MKD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Macedonia (the former Yugoslav Republic of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mazedonien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ML' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MLI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mali',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mali',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MMR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Myanmar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Myanmar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MNG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mongolia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mongolei',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MAC',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '999078',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Macao',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Macao',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MP' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MNP',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(9695[012])(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Northern Mariana Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Nördliche Marianen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MQ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MTQ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78]2\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Martinique',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Martinique',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MRT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mauritania',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mauretanien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MSR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[Mm][Ss][Rr]\\s{0,1}\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Montserrat',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Montserrat',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MLT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'MT\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[A-Z]{3} ?\\d{2,4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Malta',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Malta',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MUS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}(?:\\d{2}|[A-Z]{2}\\d{3})',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mauritius',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mauritius',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MV' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MDV',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Maldives',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Malediven',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MWI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Malawi',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Malawi',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MX' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MEX',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mexico',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mexiko',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MYS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Malaysia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Malaysia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'MZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MOZ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mozambique',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mosambik',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NAM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Namibia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Namibia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NCL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '988\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'New Caledonia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Neukaledonien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NER',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Niger',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Niger',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NFK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '2899',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Norfolk Island',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Norfolkinsel',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NGA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Nigeria',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Nigeria',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NIC',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Nicaragua',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Nicaragua',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NLD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'NL\\d{9}B\\d{2}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[1-9]{1}\\d{3}([ ]?[A-Z]{2})',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Netherlands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Niederlande',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NOR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Norway',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Norwegen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NP' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NPL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Nepal',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Népal',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NRU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Nauru',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Nauru',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NIU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Niue',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Niue',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'NZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'NZL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'New Zealand',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Neuseeland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'OM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'OMN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:PC )?\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Oman',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Oman',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PAN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Panama',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Panama',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PER',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:LIMA \\d{1,2}|CALLAO 0?\\d)|[0-2]\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Peru',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Peru',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PYF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '987\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'French Polynesia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Französisch-Polynesien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PNG',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Papua New Guinea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Papua-Neuguinea',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PHL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Philippines',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Philippinen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PAK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Pakistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Pakistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'POL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'PL\\d{10}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{2}-\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Poland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Polen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SPM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78]5\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Pierre and Miquelon',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Saint-Pierre und Miquelon',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PCN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'PCRN 1ZZ',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Pitcairn',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Pitcairn',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PRI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(00[679]\\d{2})(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Puerto Rico',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Puerto Rico',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PSE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Palestine, State of',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Palästina',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PRT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'PT\\d{9}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}-\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Portugal',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Portugal',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PLW',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(969(?:39|40))(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Palau',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Palau',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'PY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'PRY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Paraguay',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Paraguay',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'QA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'QAT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Qatar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Katar',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'RE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'REU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '9[78]4\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Réunion',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Réunion',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'RO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ROU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'RO(?!0)\\d{1,10}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Romania',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Rumänien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'RS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SRB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5,6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Serbia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Serbien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'RU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'RUS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Russian Federation',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Russland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'RW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'RWA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Rwanda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Ruanda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SAU',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saudi Arabia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Saudi-Arabien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SB' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SLB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Solomon Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Salomonen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SYC',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Seychelles',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Seychellen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SDN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Sudan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Sudan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SWE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'SE\\d{12}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3} ?\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Sweden',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Schweden',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SGP',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Singapore',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Singapur',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SHN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(?:ASCN|STHL) 1ZZ',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Helena, Ascension and Tristan da Cunha',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Sankt Helena',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SVN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'SI\\d{8}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Slovenia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Slowenien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SJ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SJM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Svalbard and Jan Mayen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Svalbard und Jan Mayen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SVK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_pattern' => 'SK\\d{10}',
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3} ?\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 1,
        'translations' => [
            'en-GB' => [
                // set by a migration that corrected this translation
                'updated_at' => true,
                'name' => 'Slovakia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                // set by a migration that corrected this translation
                'updated_at' => true,
                'name' => 'Slowakei',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SLE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Sierra Leone',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Sierra Leone',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SMR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '4789\\d',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'San Marino',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'San Marino',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SEN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Senegal',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Senegal',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SOM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[A-Z]{2} ?\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Somalia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Somalia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SUR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Suriname',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Suriname',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SSD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'South Sudan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Südsudan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ST' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'STP',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Sao Tome and Principe',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'São Tomé und Príncipe',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SV' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SLV',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'CP [1-3][1-7][0-2]\\d',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'El Salvador',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'El Salvador',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SX' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SXM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Sint Maarten (Dutch part)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Sint Maarten (niederl. Teil)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SYR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Syrian Arab Republic',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Syrien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'SZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'SWZ',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[HLMS]\\d{3}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Swaziland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Swasiland',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TCA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'TKCA 1ZZ',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Turks and Caicos Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Turks- und Caicosinseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TD' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TCD',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Chad',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tschad',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ATF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'French Southern Territories',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Französische Süd- und Antarktisgebiete',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TGO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Togo',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Togo',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TH' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'THA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Thailand',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Thailand',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TJ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TJK',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Tajikistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tadschikistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TKL',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Tokelau',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tokelau',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TL' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TLS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Timor-Leste',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Timor-Leste',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TKM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Turkmenistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Turkmenistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TUN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Tunisia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tunesien',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TO' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TON',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Tonga',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tonga',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TR' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TUR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Turkey',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Türkei',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TTO',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Trinidad and Tobago',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Trinidad und Tobago',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TV' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TUV',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Tuvalu',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tuvalu',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TWN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{3}(?:\\d{2})?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Taiwan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Taiwan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'TZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'TZA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4,5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Tanzania, United Republic of',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Tansania',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'UA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'UKR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Ukraine',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Ukraine',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'UG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'UGA',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Uganda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Uganda',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'UM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'UMI',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '96898',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'United States Minor Outlying Islands',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Kleinere Inselbesitzungen der Vereinigten Staaten',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'US' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'USA',
        'display_state_in_registration' => 1,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(\\d{5})(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                // set by a migration that corrected this translation
                'updated_at' => true,
                'name' => 'United States of America',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                // set by a migration that corrected this translation
                'updated_at' => true,
                'name' => 'Vereinigte Staaten von Amerika',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
        'states' => [
            'US-AK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Alaska',
                    ],
                ],
            ],
            'US-AL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Alabama',
                    ],
                ],
            ],
            'US-AR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Arkansas',
                    ],
                ],
            ],
            'US-AZ' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Arizona',
                    ],
                ],
            ],
            'US-CA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'California',
                    ],
                ],
            ],
            'US-CO' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Colorado',
                    ],
                ],
            ],
            'US-CT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Connecticut',
                    ],
                ],
            ],
            'US-DC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'District of Columbia',
                    ],
                ],
            ],
            'US-DE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Delaware',
                    ],
                ],
            ],
            'US-FL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Florida',
                    ],
                ],
            ],
            'US-GA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Georgia',
                    ],
                ],
            ],
            'US-HI' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Hawaii',
                    ],
                ],
            ],
            'US-IA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Iowa',
                    ],
                ],
            ],
            'US-ID' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Idaho',
                    ],
                ],
            ],
            'US-IL' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Illinois',
                    ],
                ],
            ],
            'US-IN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Indiana',
                    ],
                ],
            ],
            'US-KS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kansas',
                    ],
                ],
            ],
            'US-KY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kentucky',
                    ],
                ],
            ],
            'US-LA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Louisiana',
                    ],
                ],
            ],
            'US-MA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Massachusetts',
                    ],
                ],
            ],
            'US-MD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Maryland',
                    ],
                ],
            ],
            'US-ME' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Maine',
                    ],
                ],
            ],
            'US-MI' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Michigan',
                    ],
                ],
            ],
            'US-MN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Minnesota',
                    ],
                ],
            ],
            'US-MO' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Missouri',
                    ],
                ],
            ],
            'US-MS' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Mississippi',
                    ],
                ],
            ],
            'US-MT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Montana',
                    ],
                ],
            ],
            'US-NC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Carolina',
                    ],
                ],
            ],
            'US-ND' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'North Dakota',
                    ],
                ],
            ],
            'US-NE' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Nebraska',
                    ],
                ],
            ],
            'US-NH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'New Hampshire',
                    ],
                ],
            ],
            'US-NJ' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'New Jersey',
                    ],
                ],
            ],
            'US-NM' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'New Mexico',
                    ],
                ],
            ],
            'US-NV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Nevada',
                    ],
                ],
            ],
            'US-NY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'New York',
                    ],
                ],
            ],
            'US-OH' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Ohio',
                    ],
                ],
            ],
            'US-OK' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Oklahoma',
                    ],
                ],
            ],
            'US-OR' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Oregon',
                    ],
                ],
            ],
            'US-PA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Pennsylvania',
                    ],
                ],
            ],
            'US-RI' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Rhode Island',
                    ],
                ],
            ],
            'US-SC' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'South Carolina',
                    ],
                ],
            ],
            'US-SD' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'South Dakota',
                    ],
                ],
            ],
            'US-TN' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Tennessee',
                    ],
                ],
            ],
            'US-TX' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Texas',
                    ],
                ],
            ],
            'US-UT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Utah',
                    ],
                ],
            ],
            'US-VA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Virginia',
                    ],
                ],
            ],
            'US-VT' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Vermont',
                    ],
                ],
            ],
            'US-WA' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Washington',
                    ],
                ],
            ],
            'US-WI' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wisconsin',
                    ],
                ],
            ],
            'US-WV' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'West Virginia',
                    ],
                ],
            ],
            'US-WY' => [
                'position' => 1,
                'active' => 1,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Wyoming',
                    ],
                ],
            ],
        ],
    ],
    'UY' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'URY',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Uruguay',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Uruguay',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'UZ' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'UZB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Uzbekistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Usbekistan',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VAT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '00120',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Vatican City',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Staat Vatikanstadt',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VC' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VCT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'VC\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Saint Vincent and the Grenadines',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Saint Vincent und die Grenadinen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VEN',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Venezuela (Bolivarian Republic of)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Venezuela',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VG' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VGB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => 'VG\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Virgin Islands (British)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Britische Jungferninseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VI' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VIR',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '(008(?:(?:[0-4]\\d)|(?:5[01])))(?:[ \\-](\\d{4}))?',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Virgin Islands (U.S.)',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Amerikanische Jungferninseln',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VN' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VNM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5,6}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Viet Nam',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Vietnam',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'VU' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'VUT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Vanuatu',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Vanuatu',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'WF' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'WLF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '986\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Wallis and Futuna',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Wallis und Futuna',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'WS' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'WSM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Samoa',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Samoa',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'XK' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'KOS',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '[1-7]\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Republic of Kosovo',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Republik Kosovo',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'YE' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'YEM',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Yemen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Jemen',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'YT' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'MYT',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '976\\d{2}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Mayotte',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Mayotte',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ZA' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ZAF',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{4}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'South Africa',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Republik Südafrika',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ZM' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ZMB',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'default_postal_code_pattern' => '\\d{5}',
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Zambia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Sambia',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
    'ZW' => [
        'position' => 10,
        'active' => 1,
        'iso3' => 'ZWE',
        'display_state_in_registration' => 0,
        'force_state_in_registration' => 0,
        'check_vat_id_pattern' => 0,
        'vat_id_required' => 0,
        'customer_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'company_tax' => [
            'amount' => 0,
            'enabled' => 0,
            'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
        ],
        'check_advanced_postal_code_pattern' => 0,
        'check_postal_code_pattern' => 0,
        'postal_code_required' => 1,
        'shipping_available' => 1,
        'is_eu' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Zimbabwe',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
            'de-DE' => [
                'name' => 'Simbabwe',
                'address_format' => [
                    [
                        'address/company',
                        'symbol/dash',
                        'address/department',
                    ],
                    [
                        'address/first_name',
                        'address/last_name',
                    ],
                    [
                        'address/street',
                    ],
                    [
                        'address/zipcode',
                        'address/city',
                    ],
                    [
                        'address/country',
                    ],
                ],
            ],
        ],
    ],
];
