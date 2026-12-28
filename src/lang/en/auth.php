<?php

declare(strict_types=1);

return [
    'failed' => 'These credentials do not match our records.',
    'password' => 'The password is incorrect.',
    'throttle' => 'Too many sign-in attempts. Please try again in :seconds seconds.',
    'registered' => 'You have successfully registered.',
    'terms_not_accepted' => 'To create the account you have to accept the terms and conditions.',
    'verification_failed' => 'The verification link is invalid.',
    'email_verified' => 'Your email has been verified.',
    'verification_link_sent' => 'A new verification link has been sent.',
    'verification_link_throttled' => 'You asked for a link a moment ago. Wait a little before asking for another.',
    'verification_link_unavailable' => 'The link cannot be sent right now. Try again later.',
    'email_verification_required' => 'Verify your email address to continue.',
    'public_name' => [
        'required' => 'Choose your public name to continue.',
        'saved' => 'Public name saved.',
    ],
    'profile_updated' => 'Settings updated successfully.',
    'password_incorrect' => 'The current password is incorrect.',
    'password_changed' => 'Password updated successfully.',
    'mail_preferences_saved' => 'Mail preferences saved.',
    'mail_pause_started' => 'Optional mail paused.',
    'mail_pause_ended' => 'You have resumed optional mail.',
    'mail_preferences_not_editable' => 'That mail category cannot be changed.',
    'email_change_verification_failed' => 'The verification link is invalid or has expired.',
    'email_changed' => 'Your email has been updated successfully.',
    'email_change_pending' => 'A verification email has been sent to your new address.',

    // Email notification for pending email change
    'verify_email_change_subject' => 'Verify your new email address',
    'verify_email_change_line1' => 'You have requested to change your email address. Click the button below to verify your new address.',
    'verify_email_change_action' => 'Verify email address',
    'verify_email_change_line2' => 'If you did not request this change, you can ignore this email.',

    // Welcome email notification
    'welcome_subject' => 'Welcome to :app!',
    'welcome_greeting' => 'Hello, :name!',
    'welcome_line1' => 'Thank you for registering at :app. We are delighted to have you with us.',
    'welcome_line2' => 'You can now access your account and enjoy all the features of our community.',
    'welcome_action' => 'Sign in',
    'welcome_preferences' => 'In your account settings you can choose which emails you want to receive.',
    'welcome_line3' => 'We hope to see you soon at our events!',
    'welcome_editable' => [
        'label' => 'Welcome',
        'description' => 'Sent to every person when their account is created, from the site or the panel.',
        'sample_name' => 'Ana García',
        'placeholders' => [
            'name' => 'Name of the person',
            'site' => 'Name of the site',
            'login_url' => 'Sign-in link',
            'profile_url' => 'Link to the account settings',
        ],
    ],

    // Sign-in challenge (core#770)
    'two_factor' => [
        'invalid_code' => 'The code is not valid or has already been used.',
        'unavailable' => 'We cannot check the code right now. Please try again in a few minutes.',
        'too_many_attempts' => 'Too many codes in a row. Please try again in :seconds seconds.',
        'sign_in_again' => 'Please sign in again.',
        'too_many_failures' => 'Too many wrong codes. Please sign in again.',
        'recovery_codes_left' => '{0} You have used your last recovery code: generate new ones in your account settings.|{1} You have :count recovery code left.|[2,*] You have :count recovery codes left.',
    ],
];
