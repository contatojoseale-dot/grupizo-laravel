<?php

declare(strict_types=1);

return [
    'title' => 'Blocklist',
    'header' => [
        'description_before_emphasis' => 'Block a person once. They will be automatically removed from the groups and Communities of',
        'description_emphasis' => 'all your clients',
        'add_person' => 'Add person',
    ],
    'protection' => [
        'label' => 'How protection works',
        'title' => 'Cross-client protection',
        'description' => 'When a person joins, Grupizo checks the account blocklist and requests removal across all connected numbers you manage.',
        'count' => [
            'one' => ':count protected person',
            'other' => ':count protected people',
        ],
    ],
    'search' => [
        'placeholder' => 'Search by name, phone number, or reason',
        'action' => 'Search',
        'clear' => 'Clear',
    ],
    'empty' => [
        'list_title' => 'Your blocklist is empty',
        'search_title' => 'No results found',
        'list_description' => 'Add a phone number to enable global protection.',
        'search_description' => 'Try searching for a different name or phone number.',
    ],
    'list' => [
        'person' => 'Person',
        'reason' => 'Reason',
        'added_at' => 'Added on',
        'action' => 'Action',
        'unnamed' => 'No name provided',
        'no_reason' => 'No reason provided',
        'remove' => 'Remove',
    ],
    'pagination' => [
        'label' => 'Pagination',
        'previous' => 'Previous',
        'next' => 'Next',
        'page_of' => 'Page :page of :total',
    ],
    'add' => [
        'heading' => 'Add to blocklist',
        'description' => 'This phone number will be blocked across all clients and connected numbers on this account.',
        'phone' => 'Phone number',
        'phone_example' => '+55 11 99999-9999',
        'name' => 'Name',
        'name_hint' => 'How you identify this person',
        'reason' => 'Reason',
        'reason_example' => 'E.g.: recurring spam',
        'global_title' => 'Global application',
        'global_description' => 'No matter which client is active, this rule belongs to your account.',
        'button' => 'Add to blocklist',
    ],
    'remove' => [
        'kicker' => 'Remove protection',
        'heading' => 'Remove from blocklist?',
        'description_after_name' => 'will be able to join your account’s groups and Communities again.',
        'fallback_person' => 'This person',
    ],
    'success' => [
        'added_no_connection' => 'Person added to the blocklist. Protection will be applied as soon as a WhatsApp account is connected.',
        'added_queued' => 'Person added to the blocklist. Preventive removal has been queued for all your connected numbers.',
        'added_rule_active' => 'Person added to the blocklist. The rule is already active for future joins.',
        'removed' => 'Person removed from the blocklist.',
    ],
    'errors' => [
        'phone_invalid' => 'Enter a valid phone number with area code and country code.',
        'phone_lookup_invalid' => 'Invalid phone number.',
        'name_too_long' => 'The name can have at most 120 characters.',
        'reason_too_long' => 'The reason can have at most 240 characters.',
        'confirm_failed' => 'We could not confirm the blocklist.',
        'not_found' => 'This entry was not found in your blocklist.',
        'unknown_action' => 'Unrecognized action.',
        'action_failed' => 'We couldn’t complete this action right now. Please try again in a few moments.',
    ],
];
