<?php

declare(strict_types=1);

return [
    'greeting' => 'Hello, {{nome}}!',
    'help' => 'If you need help, contact us at {{email_suporte}}.',
    'signature' => 'The Grupizo team',
    'categories' => [
        'account_security' => 'Account and security',
        'team' => 'Team',
        'reports' => 'Reports',
    ],
    'templates' => [
        'account.email_confirmation' => [
            'name' => 'Email confirmation',
            'description' => 'Verifies the address used for registration.',
            'subject' => 'Confirm your Grupizo email',
            'message' => 'Confirm your email to activate the account for {{empresa}}. This link expires in {{expiration_hours}} hours.',
            'cta' => 'Confirm my email',
        ],
        'account.welcome' => [
            'name' => 'Welcome',
            'description' => 'Welcomes the customer after account activation.',
            'subject' => 'Welcome to Grupizo, {{nome}}!',
            'message' => 'Your account is ready. You can organize clients, connect WhatsApp and create your first campaign.',
            'cta' => 'Open my account',
        ],
        'account.password_recovery' => [
            'name' => 'Password recovery',
            'description' => 'Sends the secure password reset link.',
            'subject' => 'Reset your Grupizo password',
            'message' => 'We received a request to reset your password. This link expires in {{expiration_hours}} hour(s). If you did not request this, ignore this message.',
            'cta' => 'Create a new password',
        ],
        'account.password_changed' => [
            'name' => 'Password changed',
            'description' => 'Confirms a completed password change.',
            'subject' => 'Your password was changed',
            'message' => 'Your account password was changed at {{changed_at}}. If you do not recognize this change, secure your account immediately.',
            'cta' => 'Review security',
        ],
        'account.two_factor_code' => [
            'name' => 'Two-factor authentication code',
            'description' => 'Delivers a temporary access code.',
            'subject' => '{{code}} is your Grupizo code',
            'message' => 'Enter {{code}} to continue. The code expires in {{expiration_minutes}} minutes. Never share it.',
        ],
        'account.suspicious_login' => [
            'name' => 'New sign-in or device',
            'description' => 'Flags a sign-in that may need review.',
            'subject' => 'New sign-in to your Grupizo account',
            'message' => 'We detected a sign-in at {{login_at}} using {{device}} from {{location}}. If this was you, no action is needed.',
            'cta' => 'Review sign-ins',
        ],
        'account.email_changed' => [
            'name' => 'Account email changed',
            'description' => 'Confirms a change to the primary email.',
            'subject' => 'Your account email has changed',
            'message' => 'Your sign-in email changed from {{old_email}} to {{new_email}} at {{changed_at}}. Contact us if you do not recognize this change.',
        ],
        'account.access_status' => [
            'name' => 'Account blocked or restored',
            'description' => 'Notifies the user of an access change.',
            'subject' => 'Important update about your account',
            'message' => 'Your account access is {{access_status}}. Reason: {{reason}}. {{next_step}}',
        ],
        'team.invitation' => [
            'name' => 'Team invitation',
            'description' => 'Invites someone to join a team.',
            'subject' => 'You were invited to the {{empresa}} team',
            'message' => '{{inviter_name}} invited you to collaborate at {{empresa}}. The invitation expires in {{expiration_days}} days.',
            'cta' => 'Accept invitation',
        ],
        'team.invitation_accepted' => [
            'name' => 'Invitation accepted',
            'description' => 'Notifies the owner that someone joined.',
            'subject' => '{{member_name}} joined the {{empresa}} team',
            'message' => '{{member_name}} ({{member_email}}) accepted the invitation and now has access to the organization.',
            'cta' => 'Manage team',
        ],
        'team.member_removed' => [
            'name' => 'Member removed',
            'description' => 'Confirms removal of access.',
            'subject' => 'Your access to {{empresa}} was removed',
            'message' => '{{removed_by}} removed your access to {{empresa}} at {{changed_at}}. Your personal account remains secure.',
        ],
        'team.permissions_changed' => [
            'name' => 'Permissions changed',
            'description' => 'Notifies users of relevant access changes.',
            'subject' => 'Your permissions at {{empresa}} have changed',
            'message' => '{{changed_by}} updated your permissions. Your new access: {{permission_summary}}.',
            'cta' => 'Review my access',
        ],
        'report.ready' => [
            'name' => 'Requested report is ready',
            'description' => 'Notifies the user when generation ends.',
            'subject' => 'Your report {{report_name}} is ready',
            'message' => 'The report for campaign {{campaign_name}} covering {{report_period}} is ready.',
            'cta' => 'Open report',
        ],
        'report.delivered' => [
            'name' => 'Report sent',
            'description' => 'Confirms delivery of a requested report.',
            'subject' => 'Report {{report_name}} sent',
            'message' => 'The report for campaign {{campaign_name}} was sent to {{recipient_email}} at {{sent_at}}.',
        ],
        'report.monthly' => [
            'name' => 'Monthly report',
            'description' => 'Monthly summary for customers who opt in.',
            'subject' => 'Monthly summary for campaign {{campaign_name}}',
            'message' => 'Your {{report_month}} report is ready: {{member_total}} current members, {{growth_rate}} growth and {{evasion_rate}} departures.',
            'cta' => 'Open full report',
        ],
    ],
];
