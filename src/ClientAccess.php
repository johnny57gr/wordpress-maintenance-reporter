<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Site-specific explicit permission. Never adds roles or WordPress capabilities. */
final class ClientAccess
{
    /** Native uninstall revokes site-local report permission, including retained-data installs. */
    public static function revokeAll(): void
    {
        Capabilities::require(Capabilities::MANAGE);
        if (is_multisite()) { throw new \RuntimeException('Single site only.'); }
        $primary = Storage\Primary::open();
        $primary->begin();
        try { Authority::freshPermission($primary); $primary->commit(); }
        catch (\Throwable $error) { $primary->rollback(); throw $error; }
        unset($primary);
        // Core invalidates each affected user-meta cache. Never touch roles or capabilities.
        delete_metadata('user', 0, self::key(), '', true);
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        try {
            $remaining = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$wpdb->usermeta}` WHERE meta_key=%s", self::key()));
            if ($wpdb->last_error !== '' || $remaining === null || (int) $remaining !== 0) {
                throw new \RuntimeException('Client access revocation incomplete.');
            }
        } finally { $wpdb->suppress_errors($previous); }
    }

    public static function key(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'maintenance_reporter_access';
    }

    public static function allowed(): bool
    {
        return !is_multisite() && is_user_logged_in() && (current_user_can(Capabilities::MANAGE)
            || (current_user_can('read') && is_user_member_of_blog(get_current_user_id())
                && get_user_meta(get_current_user_id(), self::key(), true) === '1'));
    }

    public static function screen(): void
    {
        Capabilities::require(Capabilities::MANAGE);
        if (is_multisite()) { throw new \RuntimeException('Single site only.'); }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            check_admin_referer('mr_client_access');
            $id = $_POST['user_id'] ?? '';
            $operation = $_POST['access'] ?? '';
            if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || !get_userdata((int) $id)
                || !is_string($operation) || !in_array($operation, ['grant', 'revoke'], true)
                || !is_user_member_of_blog((int) $id)
                || ($operation === 'revoke' && ($_POST['confirm_revoke'] ?? '') !== '1')) {
                echo '<div class="notice notice-error"><p>' . esc_html__('Choose an existing WordPress user belonging to this site and a valid action.', 'maintenance-reporter') . '</p></div>';
            } else {
                if ($operation === 'grant') { update_user_meta((int) $id, self::key(), '1'); }
                else { delete_user_meta((int) $id, self::key()); }
                $expected = $operation === 'grant' ? '1' : '';
                if (get_user_meta((int) $id, self::key(), true) !== $expected) { throw new \RuntimeException('Access save failed.'); }
                echo '<div class="notice notice-success"><p>' . esc_html__('Client report access saved.', 'maintenance-reporter') . '</p></div>';
            }
        }
        echo '<div class="mr-panel"><p>' . esc_html__('Grant read-only access to all monthly reports and client-facing maintenance records for this WordPress site, including historical months. Use a subscriber account for clients. Administrators already have access. Revocation applies to subsequent requests; previously viewed or printed copies cannot be recalled.', 'maintenance-reporter') . '</p>';
        echo '<p><strong>' . esc_html__('Client report link', 'maintenance-reporter') . '</strong><br><a href="' . esc_url(admin_url('admin-post.php?action=mr_report_selector')) . '">' . esc_html(admin_url('admin-post.php?action=mr_report_selector')) . '</a></p><p class="description">' . esc_html__('Share this link with authorized clients. It opens the private month selector even when WooCommerce restricts dashboard navigation. Login and explicit report access are required.', 'maintenance-reporter') . '</p>';
        echo '<form method="get" class="mr-filters" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="maintenance-reporter-clients"><div><label for="mr-user-search">' . esc_html__('Find a WordPress user', 'maintenance-reporter') . '</label>';
        $search = $_GET['user_search'] ?? '';
        if (!is_string($search) || strlen($search) > 100 || preg_match('//u', $search) !== 1) { $search = ''; }
        echo '<input id="mr-user-search" type="search" name="user_search" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Name, username or email', 'maintenance-reporter') . '"></div><button class="button">' . esc_html__('Search users', 'maintenance-reporter') . '</button></form>';
        $args = ['number' => 51, 'orderby' => 'display_name', 'order' => 'ASC', 'blog_id' => get_current_blog_id()];
        if ($search !== '') { $args['search'] = '*' . $search . '*'; $args['search_columns'] = ['user_login', 'user_email', 'display_name']; }
        $matches = get_users($args);
        echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=maintenance-reporter-clients')) . '">';
        wp_nonce_field('mr_client_access');
        echo '<input type="hidden" name="access" value="grant"><p><label for="mr-user-id">' . esc_html__('Select user', 'maintenance-reporter') . '</label> <select id="mr-user-id" name="user_id" required><option value="">' . esc_html__('Choose an account', 'maintenance-reporter') . '</option>';
        foreach (array_slice($matches, 0, 50) as $user) { echo '<option value="' . (int) $user->ID . '">' . esc_html($user->display_name . ' (' . $user->user_login . ') · ' . $user->user_email) . '</option>'; }
        echo '</select></p>';
        if (count($matches) > 50) { echo '<p class="description">' . esc_html__('First 50 matches shown. Refine your search to find another account.', 'maintenance-reporter') . '</p>'; }
        if (!$matches) { echo '<p>' . esc_html__('No matching accounts. Try another name or email.', 'maintenance-reporter') . '</p>'; }
        submit_button(__('Grant report access', 'maintenance-reporter'));
        echo '</form><p><a href="' . esc_url(admin_url('users.php')) . '">' . esc_html__('Manage WordPress users', 'maintenance-reporter') . '</a></p></div><div class="mr-panel"><h2>' . esc_html__('Explicitly authorized accounts', 'maintenance-reporter') . '</h2><p class="description">' . esc_html__('Administrators retain access through their existing permission, even if an explicit grant is revoked.', 'maintenance-reporter') . '</p>';
        $rawPage = $_GET['grants_page'] ?? '1';
        $grantPage = is_string($rawPage) && preg_match('/^[1-9][0-9]{0,5}$/D', $rawPage) ? (int) $rawPage : 1;
        $users = get_users(['meta_key' => self::key(), 'meta_value' => '1', 'number' => 26, 'offset' => ($grantPage - 1) * 25, 'orderby' => 'ID', 'order' => 'ASC', 'blog_id' => get_current_blog_id()]);
        // Fetch one extra for navigation; pages advance by 25, never skipping an account.
        echo '<div class="mr-table-scroll"><table class="widefat"><thead><tr><th scope="col">' . esc_html__('WordPress user', 'maintenance-reporter') . '</th><th scope="col">' . esc_html__('Access', 'maintenance-reporter') . '</th><th scope="col">' . esc_html__('Action', 'maintenance-reporter') . '</th></tr></thead><tbody>';
        foreach (array_slice($users, 0, 25) as $user) {
            echo '<tr><td><strong>' . esc_html($user->display_name) . '</strong><small class="mr-muted">' . esc_html($user->user_login . ' · ' . $user->user_email) . '</small></td><td>' . esc_html__('All monthly reports · read only', 'maintenance-reporter') . '</td><td><form method="post" class="mr-revoke" action="' . esc_url(admin_url('admin.php?page=maintenance-reporter-clients')) . '" data-confirm="' . esc_attr__('Revoke report access for this account? Previously saved or printed copies remain available.', 'maintenance-reporter') . '">';
            wp_nonce_field('mr_client_access');
            echo '<input type="hidden" name="user_id" value="' . (int) $user->ID . '"><input type="hidden" name="access" value="revoke"><button class="button">' . esc_html__('Revoke access', 'maintenance-reporter') . '</button><noscript><label><input type="checkbox" name="confirm_revoke" value="1" required> ' . esc_html__('Confirm revocation', 'maintenance-reporter') . '</label></noscript></form></td></tr>';
        }
        if (!$users) { echo '<tr><td colspan="3">' . esc_html__('No explicit client grants on this page.', 'maintenance-reporter') . '</td></tr>'; }
        echo '</tbody></table></div><div class="mr-actions mr-pagination">';
        if ($grantPage > 1) { echo '<a class="button" href="' . esc_url(add_query_arg('grants_page', $grantPage - 1, admin_url('admin.php?page=maintenance-reporter-clients'))) . '">' . esc_html__('Previous accounts', 'maintenance-reporter') . '</a>'; }
        if (count($users) > 25) { echo '<a class="button" href="' . esc_url(add_query_arg('grants_page', $grantPage + 1, admin_url('admin.php?page=maintenance-reporter-clients'))) . '">' . esc_html__('More accounts', 'maintenance-reporter') . '</a>'; }
        echo '</div></div>';
    }
}
