<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_run() {
    global $wpdb;
    if (get_option('echelon_payments_schema') !== '2') return;
    try { echelon_payments_lock('worker'); } catch (Throwable $e) { return; }
    try {
        $deadline = microtime(true) + 20;
        $now = gmdate('Y-m-d H:i:s');
        $events = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('events') . " WHERE state='pending' AND due_at<=%s ORDER BY due_at,event_id LIMIT 25", $now));
        foreach ($events as $event) {
            if (microtime(true) > $deadline) break;
            try {
                echelon_payments_process_event($event);
                echelon_payments_update('events', ['state' => 'done', 'error_code' => ''], ['event_id' => $event->event_id]);
            } catch (Throwable $e) {
                $tries = (int) $event->tries + 1;
                echelon_payments_update('events', ['tries' => $tries, 'state' => $tries >= 10 ? 'dead' : 'pending', 'error_code' => echelon_payments_safe_error($e), 'due_at' => gmdate('Y-m-d H:i:s', time() + min(3600, 30 * (2 ** min($tries, 7))))], ['event_id' => $event->event_id]);
                echelon_payments_log('event_retry', $event->operation_id);
            }
        }
        $payments = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . echelon_payments_table('requests') . ' WHERE next_check<=%s ORDER BY next_check,id LIMIT 20', $now));
        foreach ($payments as $id) {
            if (microtime(true) > $deadline) break;
            try { echelon_payments_reconcile($id); }
            catch (Throwable $e) {
                echelon_payments_update('requests', ['exception_code' => echelon_payments_safe_error($e), 'next_check' => gmdate('Y-m-d H:i:s', time() + 300)], ['id' => $id]);
                echelon_payments_log('reconcile_retry', $id);
            }
        }
        echelon_payments_send_notifications();
        echelon_payments_db($wpdb->query($wpdb->prepare('DELETE FROM ' . echelon_payments_table('limits') . ' WHERE expires_at<%s LIMIT 500', $now)));
        update_option('echelon_payments_worker_at', time(), false);
    } finally { echelon_payments_unlock('worker'); }
}
function echelon_payments_send_notifications() {
    global $wpdb;
    $jobs = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('outbox') . " WHERE state='pending' AND due_at<=%s ORDER BY due_at LIMIT 20", gmdate('Y-m-d H:i:s')));
    foreach ($jobs as $job) {
        $p = echelon_payments_get($job->request_id);
        clean_post_cache($p->reservation_id);
        if (get_post_meta($p->reservation_id, '_echelon_status', true) !== 'confirmed') {
            echelon_payments_update('outbox', ['state' => 'skipped'], ['id' => $job->id]);
            continue;
        }
        $to = $job->audience === 'admin' ? echelon_reservation_setting('admin_notification_email') : get_post_meta($p->reservation_id, '_echelon_customer_email', true);
        if (!is_email($to)) { echelon_payments_update('outbox', ['state' => 'skipped'], ['id' => $job->id]); continue; }
        // Reuse the existing branded email template; never trigger the admin POST handler.
        $ok = echelon_send_reservation_email($to, 'Reservation confirmed — ' . get_post_meta($p->reservation_id, '_echelon_reference', true), echelon_render_reservation_email($p->reservation_id, 'confirmed', $job->audience));
        $tries = (int) $job->tries + 1;
        echelon_payments_update('outbox', ['state' => $ok ? 'sent' : ($tries >= 8 ? 'dead' : 'pending'), 'tries' => $tries, 'due_at' => gmdate('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** min($tries, 6))))], ['id' => $job->id]);
    }
}
