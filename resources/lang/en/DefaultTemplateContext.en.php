<?php
declare(strict_types=1);

/**
 * Shared UI strings — en locale.
 *
 * Contains ONLY strings used by DefaultTemplateContext itself on every page.
 * Page-specific strings (title, description, keywords, controller strings)
 * belong in the page's own file: lang/en/{PageFileName}.php
 *
 * user.nav.* keys live here (not in User.en.php) because DefaultTemplateContext
 * calls t() on these on EVERY page request — they must always be loaded.
 */
return [
    'generated_in' => 'Generated in:',
    'table_scroll_label' => 'Scrollable data table',
    'skip_content' => 'Skip to content',
    'form_expired' => 'This form expired before it was sent. Please fill it in again.',
    'go_top'       => 'Go top',

    // User nav — shown in the header on every page
    'user.nav.guest'    => 'Login',

    // Admin nav — shown when the user is an admin
    'admin.nav.home'     => 'Dashboard',
    'admin.nav.news'     => 'News',
    'admin.nav.comments' => 'Comments',
    'admin.nav.users'    => 'Users',
    'admin.nav.banlist'  => 'Banlist',
    'admin.nav.navbar'   => 'Navbar',
    'admin.nav.pages'    => 'Routing',
    'admin.nav.notes'    => 'Notes',
    'admin.nav.label'    => 'Administration',

    // Admin dashboard groups (the admin navbar and the dashboard)
    'admin.group.users'   => 'Users and access',
    'admin.group.content' => 'Content',
    'admin.group.modules' => 'Modules',
    'admin.group.system'  => 'System',

    // Landmark names, for screen readers
    'nav.main_label' => 'Site',
    'nav.user_label' => 'Account',
    'messages_label' => 'Messages',

    // Footer
    'footer.your_address' => 'Your address, as this site sees it',
];