<?php

declare(strict_types=1);

return [
    'forbidden' => [
        'title' => 'Access restricted',
        'description' => 'Only the company owner can make changes in this area.',
        'back' => 'Back to My account',
    ],
    'join' => [
        'not_found' => 'Link not found',
        'invalid_address' => 'Check the address you received and try again.',
        'unpublished' => 'This address doesn\'t belong to a published campaign.',
        'unavailable' => 'Campaign unavailable',
        'paused' => 'This campaign has been paused or ended. Contact the company that sent you the link.',
        'capacity_unavailable' => 'Spaces temporarily unavailable',
        'capacity_full' => 'This campaign\'s Communities have reached their current capacity. Please try again later.',
        'invalid_link' => 'Check the link you received and try again.',
        'link_unavailable' => 'Link temporarily unavailable',
        'preparing_group' => 'A group is still being prepared for this link. Please try again shortly.',
        'preparing_invite' => 'Preparing invitation',
        'confirming_community' => 'The Community is still being confirmed on WhatsApp. Please try again shortly.',
        'awaiting_invite' => 'WhatsApp hasn\'t provided this Community\'s invitation yet. Please try again shortly.',
        'invite_unavailable' => 'Invitation temporarily unavailable',
        'confirmation_failed' => 'We couldn\'t confirm the Community invitation on WhatsApp. Please try again shortly.',
        'preparing_next_group' => 'Preparing a new group',
        'community_missing' => 'We couldn\'t find this campaign\'s Community. Please try again shortly.',
        'previous_group_full' => 'The previous group has reached capacity. Try this same link again shortly.',
        'group_created' => 'The group has been created and its invitation is being prepared. Please try again shortly.',
        'updating_group' => 'This link is being updated for the next group. Please try again shortly.',
        'group_invite_pending' => 'The group has already been created. Its invitation will be available through this same link shortly.',
        'kicker' => 'Campaign link',
    ],
    'support' => [
        'invalid_session' => 'Invalid support session.',
        'confirm' => 'Confirm that changes will be audited.',
        'write_enabled' => 'Changes are enabled in support mode. All actions will be audited.',
        'read_only' => 'Support mode is read-only again.',
        'invalid_action' => 'Invalid support action.',
        'missing' => 'Access not found.',
        'expired' => 'This support access has expired or has already been used.',
        'unavailable_user' => 'The selected user is unavailable.',
        'confirm_write' => 'You\'re enabling changes during a support session. All actions will be recorded in the audit log. Do you want to continue?',
    ],
];
