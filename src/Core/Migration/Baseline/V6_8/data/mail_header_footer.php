<?php declare(strict_types=1);

/**
 * The default header and footer of the mails.
 */
return [
    'system_default' => 1,
    'translations' => [
        'en-GB' => [
            'name' => 'Default email footer',
            'description' => 'Default email footer derived from basic information',
            'footer_html' => '<div style="font-family:arial; font-size:12px;">
    Address:<br>
    {{ config(\'core.basicInformation.address\')|raw }}
    <br>
    Bank account:<br>
    {{ config(\'core.basicInformation.bankAccount\')|raw }}
</div>
',
            'footer_plain' => '

        Address:
        {{ config(\'core.basicInformation.address\')|striptags(\'<br>\')|replace({"<br>":"\\n"}) }}

        Bank account:
        {{ config(\'core.basicInformation.bankAccount\')|striptags(\'<br>\')|replace({"<br>":"\\n"}) }}
',
        ],
        'de-DE' => [
            'name' => 'Standard-E-Mail-Fußzeile',
            'description' => 'Standard-E-Mail-Fußzeile basierend auf den Stammdaten',
            'footer_html' => '<div style="font-family:arial; font-size:12px;">
    Adresse:<br>
    {{ config(\'core.basicInformation.address\')|raw }}
    <br>
    Bankverbindung:<br>
    {{ config(\'core.basicInformation.bankAccount\')|raw }}
</div>
',
            'footer_plain' => '

        Adresse:
        {{ config(\'core.basicInformation.address\')|striptags(\'<br>\')|replace({"<br>":"\\n"}) }}

        Bankverbindung:
        {{ config(\'core.basicInformation.bankAccount\')|striptags(\'<br>\')|replace({"<br>":"\\n"}) }}
',
        ],
    ],
];
