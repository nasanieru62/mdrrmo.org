<?php
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/auth.php';

$page = param($_GET, 'page', 'home');
try {
    switch ($page) {
        case 'login':
        case 'register':
        case 'verify':
        case 'forgot':
        case 'reset':
        case 'logout':
        case 'profile':
            handle_auth($page);
            break;
        case 'users':
        case 'user-review':
            require APP_ROOT . '/admin/users.php';
            handle_admin_users($page);
            break;
        case 'requests':
        case 'request-new':
        case 'request':
            require APP_ROOT . '/includes/requests.php';
            handle_requests($page);
            break;
        case 'request-review':
            require APP_ROOT . '/admin/request-review.php';
            handle_request_review();
            break;
        case 'donations':
            if ((current_user()['role'] ?? '') === 'admin') {
                require APP_ROOT . '/admin/donations.php';
                handle_admin_donations($page);
            } else {
                require APP_ROOT . '/donor/donations.php';
                handle_donor_donations($page);
            }
            break;
        case 'donation-review':
            require APP_ROOT . '/admin/donations.php';
            handle_admin_donations($page);
            break;
        case 'donate':
        case 'donation':
            require APP_ROOT . '/donor/donations.php';
            handle_donor_donations($page);
            break;
        case 'inventory':
        case 'inventory-new':
            require APP_ROOT . '/admin/inventory.php';
            handle_inventory($page);
            break;
        case 'programs':
        case 'campaign':
        case 'event':
            require APP_ROOT . '/includes/programs.php';
            handle_public_programs($page);
            break;
        case 'campaigns':
        case 'events':
        case 'campaign-edit':
        case 'event-edit':
            require APP_ROOT . '/admin/programs.php';
            handle_admin_programs($page);
            break;
        case 'distributions':
            if ((current_user()['role'] ?? '') === 'admin') {
                require APP_ROOT . '/admin/distributions.php';
                handle_admin_distributions($page);
            } else {
                require APP_ROOT . '/beneficiary/distributions.php';
                handle_beneficiary_distributions($page);
            }
            break;
        case 'distribution-new':
            require APP_ROOT . '/admin/distributions.php';
            handle_admin_distributions($page);
            break;
        case 'distribution-manage':
            require APP_ROOT . '/admin/distribution-detail.php';
            handle_admin_distribution_detail();
            break;
        case 'distribution':
            require APP_ROOT . '/beneficiary/distributions.php';
            handle_beneficiary_distributions($page);
            break;
        case 'dashboard':
            require APP_ROOT . '/admin/dashboard.php';
            handle_dashboard();
            break;
        case 'activity':
            require APP_ROOT . '/admin/activity.php';
            handle_activity();
            break;
        case 'media':
            serve_media();
        case 'home':
        case 'posts':
        case 'post-edit':
        case 'post':
            require APP_ROOT . '/includes/feed.php';
            handle_feed($page);
            break;
        case 'forum':
        case 'forum-new':
        case 'topic':
            require APP_ROOT . '/includes/forum.php';
            handle_forum($page);
            break;
        case 'inbox':
        case 'message-new':
        case 'thread':
        case 'moderation':
        case 'message-review':
            require APP_ROOT . '/includes/messages.php';
            handle_messages($page);
            break;
        case 'notifications':
        case 'notification':
            require APP_ROOT . '/includes/notifications.php';
            handle_notifications($page);
            break;
        default:
            http_error(404, 'Page unavailable', 'The page could not be found.');
    }
} catch (InvalidArgumentException $exception) {
    if (posted()) {
        flash('error', $exception->getMessage());
        $return = $_GET;
        unset($return['page']);
        redirect($page, $return);
    }
    http_error(400, 'Check the request', $exception->getMessage());
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Municipal Bayanihan is temporarily unavailable. Please try again.';
}
