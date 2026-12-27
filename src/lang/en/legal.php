<?php

declare(strict_types=1);

return [
    'privacy_policy' => 'Privacy policy',
    'legal_notice' => 'Legal notice',
    'cookie_policy' => 'Cookie policy',
    'terms_and_conditions' => 'Terms and conditions',
    'last_updated' => 'Last updated',
    // What stands for the data protection address when the site has neither that one nor a general one
    'contact_fallback' => "the association's contact address",
    // The clauses below fill the labels of the privacy policy (core#1061, see RetentionLabel). The published
    // text is the Spanish one: these are kept in step with it so the key sets match.
    'retention' => [
        'years' => '{1} :count year|[2,*] :count years',
        'days' => '{1} :count day|[2,*] :count days',
        'inactivity_on' => 'while the account is active and for up to :period after its last activity. Its owner will be warned :notice before that period ends and, if they do not sign in again, the web account will be deactivated when it ends and anonymized when the grace period of that deactivation (:grace) is over. If the warning bounces or there is no record that it was sent, the account is not deactivated for inactivity. This does not apply to people who are members at that moment or to accounts with any role or function on the site besides the user one. Nor does it apply while the site cannot check who is a member. Accounts the administration deactivates are kept :period after they are deactivated, or after the last time the administration decides to keep them, and then they are anonymized. The administration is warned first',
        'inactivity_off' => 'while the account is active and until its owner asks to close it. Accounts the administration deactivates are kept with no end date, unless the administration anonymizes them',
        'guests_on' => 'they are anonymized :period after what they took part in ends, or is cancelled, and what they sent is kept without data that identifies the person',
        'guests_off' => 'they are kept until their deletion is requested',
        'former_members_on' => 'for :period. When that period ends, the record is anonymized: the member number and type, the dates of joining and leaving, the periods and the fees stay, without data that identifies the person',
        'former_members_off' => 'the record, already blocked, is kept with no end date, with its periods and fees',
        'internal_logs_on' => 'for :period from the date of each entry',
        'internal_logs_off' => 'with no end date',
        'accounting_records_on' => 'for :period from the day the accounts of the year are approved. Those of a grant, also until it is closed and that time has passed since its justification was due. Those of a loan, a deposit or money of other people, at least until it is given back',
        'accounting_records_off' => 'with no end date',
        'statistics' => [
            'months' => '{1} :count month|[2,*] :count months',
            'tool_name' => 'The tool is :name.',
            'tool_hosted_in' => 'It is hosted at :place.',
            'tool_hosted_in_alone' => 'The tool is hosted at :place.',
            'tool_provider' => 'It is served through :provider.',
            'tool_provider_alone' => 'The tool is served through :provider.',
            'recipient' => 'The provider :provider, which serves the statistics tool and receives what is measured.',
            'transfers' => 'The provider :provider, which serves the statistics tool, may treat data outside the European Economic Area. We only do so with an adequacy decision of the European Commission or with the appropriate safeguards of article 46 of the GDPR.',
            'retention' => 'The measurement data is kept :period.',
        ],
        'unavailable' => [
            'plazo_socios' => 'for the period the association has set',
            'plazo_baja' => 'the period the association has set',
            'plazo_correos' => 'the period the association has set',
            'plazo_cookies' => 'the period the association has set',
            'plazo_contactos' => 'the period the association has set',
            'plazo_peticiones' => 'the period the association has set',
            'plazo_propuestas' => 'the period the association has set',
            'plazo_registros' => 'for the period the association has set',
            'plazo_contabilidad' => 'for the period the association has set',
            'plazo_inactividad' => 'while the account is active and for the inactivity period the association has set',
            'plazo_invitados' => 'for the period the association has set for them',
        ],
    ],
];
