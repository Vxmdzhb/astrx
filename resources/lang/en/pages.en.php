<?php
declare(strict_types=1);

/**
 * Page URL slugs — en locale.
 * Full file including the 7 new admin config pages.
 */
return [
    // Framework pages
    'WORDING_MAIN'      => 'main',
    'WORDING_ERROR'     => 'error',

    // User-facing pages
    'WORDING_LOGIN'         => 'login',
    'WORDING_CAPTCHA_IMAGE' => 'captcha-image',
    'WORDING_CAPTCHA_FRAME' => 'captcha-frame',
    'WORDING_FEED'          => 'feed.xml',
    'WORDING_SITEMAP'       => 'sitemap.xml',
    'WORDING_JS_APP'        => 'js',
    'WORDING_REGISTER'  => 'register',
    'WORDING_RECOVER'   => 'recover',
    'WORDING_PROFILE'   => 'profile',
    'WORDING_SETTINGS'  => 'settings',
    'WORDING_USER_HOME' => 'user-home',
    'WORDING_USER'      => 'user',
    'WORDING_LOGOUT'    => 'logout',

    // Admin — content management
    'WORDING_ADMIN'          => 'admin',
    'WORDING_ADMIN_NEWS'     => 'admin-news',
    'WORDING_ADMIN_COMMENTS' => 'admin-comments',
    'WORDING_ADMIN_USERS'    => 'admin-users',
    'WORDING_ADMIN_BANLIST'  => 'admin-banlist',
    'WORDING_ADMIN_NAVBAR'   => 'admin-navbar',
    'WORDING_ADMIN_PAGES'    => 'admin-pages',
    'WORDING_ADMIN_NOTES'    => 'admin-notes',
    'WORDING_ADMIN_THEMES'   => 'admin-themes',

    // Admin — configuration
    'WORDING_ADMIN_CONFIG_SYSTEM'   => 'admin-config-system',
    'WORDING_ADMIN_CONFIG_ACCESS'   => 'admin-config-access',
    'WORDING_ADMIN_CONFIG_CONTENT'  => 'admin-config-content',
    'WORDING_ADMIN_CONFIG_COMMENTS' => 'admin-config-comments',
    'WORDING_ADMIN_CONFIG_CAPTCHA'  => 'admin-config-captcha',
    'WORDING_ADMIN_CONFIG_USERS'    => 'admin-config-users',
    'WORDING_ADMIN_CONFIG_MAIL'     => 'admin-config-mail',

    // Webmail
    'WORDING_ADMIN_AUDIT_LOG'            => 'admin-audit-log',
    'WORDING_ADMIN_AUDIT_LOG.title'      => 'Admin — Audit Log',
    'WORDING_ADMIN_AUDIT_LOG.description'=> 'History of all admin actions.',
    'WORDING_ADMIN_THEMES.title'         => 'Admin — Themes',
    'WORDING_ADMIN_THEMES.description'   => 'Choose the global site theme.',

    // Comments test page
    'WORDING_COMMENTS_TEST' => 'comments-test',

    // Chat
    'WORDING_ADMIN_INVITES'               => 'admin-invites',
    'WORDING_ADMIN_INVITES.title'         => 'Invitations',
    'WORDING_ADMIN_INVITES.description'   => 'Mint and revoke invite codes.',
    'WORDING_EXIT.title'                  => 'Leaving this site',
    'WORDING_EXIT.description'            => 'External link warning.',
    'WORDING_ZKP_CLIENT.title'            => 'Key login client',
    'WORDING_ZKP_CLIENT.description'      => 'The offline client for key login.',
    'WORDING_ADMIN_RETENTION'             => 'admin-retention',
    'WORDING_ADMIN_RETENTION.title'       => 'Data retention',
    'WORDING_ADMIN_RETENTION.description' => 'Age out or shred accumulated data.',
    'WORDING_ADMIN_PANIC'                 => 'admin-panic',
    'WORDING_ADMIN_PANIC.title'           => 'Panic / lockdown',
    'WORDING_ADMIN_PANIC.description'     => 'Arm or disarm the site-wide lockdown.',
    'WORDING_TWOFA'                       => 'login-2fa',
    'WORDING_ZKP_CLIENT'                  => 'zkp-client',
    'WORDING_TWOFA.title'                 => 'Two-factor verification',
    'WORDING_TWOFA.description'           => 'Second-factor login challenge.',
    'WORDING_TWOFACTOR'                   => 'settings-2fa',
    'WORDING_TWOFACTOR.title'             => 'Two-factor authentication',
    'WORDING_TWOFACTOR.description'       => 'Set up or turn off two-factor authentication.',
    'WORDING_USER_INVITES'                => 'invites',
    'WORDING_USER_INVITES.title'          => 'Invitations',
    'WORDING_USER_INVITES.description'    => 'Make invite codes for people you want on the site.',
    'WORDING_OAUTH_AUTHORIZE'             => 'oauth-authorize',
    'WORDING_OAUTH_AUTHORIZE.title'       => 'Connect an app',
    'WORDING_OAUTH_AUTHORIZE.description' => 'Let an app use your account: sign in with this site, or use your mail.',
    'WORDING_OAUTH_TOKEN'                 => 'oauth-token',
    'WORDING_OAUTH_TOKEN.title'           => 'OAuth token',
    'WORDING_OAUTH_TOKEN.description'     => 'The token endpoint for apps.',
    'WORDING_OAUTH_INTROSPECT'            => 'oauth-introspect',
    'WORDING_OAUTH_INTROSPECT.title'      => 'OAuth introspection',
    'WORDING_OAUTH_INTROSPECT.description'=> 'Where the mail server checks tokens.',
    'WORDING_OAUTH_REVOKE'                => 'oauth-revoke',
    'WORDING_OAUTH_REVOKE.title'          => 'OAuth revocation',
    'WORDING_OAUTH_REVOKE.description'    => 'Where apps give tokens back.',
    'WORDING_OAUTH_METADATA'              => 'oauth-metadata',
    'WORDING_OAUTH_METADATA.title'        => 'OAuth metadata',
    'WORDING_OAUTH_METADATA.description'  => 'The OAuth and OpenID Connect endpoints, for apps.',
    'WORDING_OAUTH_USERINFO'              => 'oauth-userinfo',
    'WORDING_OAUTH_USERINFO.title'        => 'OpenID Connect UserInfo',
    'WORDING_OAUTH_USERINFO.description'  => 'What an app with a sign-in may know of the member.',
    'WORDING_OAUTH_JWKS'                  => 'oauth-jwks',
    'WORDING_OAUTH_JWKS.title'            => 'OAuth keys',
    'WORDING_OAUTH_JWKS.description'      => 'The public keys ID tokens are signed with.',
    'WORDING_OAUTH_REGISTER'              => 'oauth-register',
    'WORDING_OAUTH_REGISTER.title'        => 'OAuth registration',
    'WORDING_OAUTH_REGISTER.description'  => 'Where apps register themselves.',
    'WORDING_MAIL_APPS'                   => 'apps',
    'WORDING_MAIL_APPS.title'             => 'Apps',
    'WORDING_MAIL_APPS.description'       => 'The apps you let use your account, mail apps included, and the apps you registered.',
    'WORDING_ADMIN_OAUTH'                 => 'admin-apps',
    'WORDING_ADMIN_OAUTH.title'           => 'Apps',
    'WORDING_ADMIN_OAUTH.description'     => 'The apps that may ask members to use their account, and who may register one.',
    'WORDING_REPORT'                      => 'report',
    'WORDING_REPORT.title'                => 'Report',
    'WORDING_REPORT.description'          => 'Report something to the moderators.',
    'WORDING_ADMIN_REPORTS'               => 'admin-reports',
    'WORDING_ADMIN_REPORTS.title'         => 'Reports',
    'WORDING_ADMIN_REPORTS.description'   => 'What members reported, in one queue.',
    'WORDING_ADMIN_LANGUAGE'              => 'admin-language',
    'WORDING_ADMIN_LANGUAGE.title'        => 'Admin — Languages',
    'WORDING_ADMIN_LANGUAGE.description'  => 'Edit translations and add languages.',


    // Keyword labels
    'WORDING_MAIN_PAGE' => 'Main Page',
    'WORDING_INDEX'     => 'Index',
    'WORDING_NOTIFICATIONS' => 'notifications',
    'WORDING_NOTIFICATIONS.title' => 'Notifications',
    'WORDING_NOTIFICATIONS.description' => 'Replies, mentions and invite codes used.',
];