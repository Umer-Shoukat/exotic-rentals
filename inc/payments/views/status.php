<?php
/** Saved-payment presentation. Retry eligibility remains owned by the verified state. */
if (!defined('ABSPATH')) exit;

$payment_lines = echelon_payments_terms_lines($p);
$terms_label = __('Payment terms', 'echelon');
$payment_terms = $payment_lines[$terms_label] ?? '';
unset($payment_lines[$terms_label]);
if (!$payment_lines) {
    $payment_lines[__('Checkout payment', 'echelon')] = strtoupper($p->currency) . ' ' . number_format($p->amount / 100, 2);
}
$booking_status = get_post_meta($p->reservation_id, '_echelon_status', true);
$checkout_error_code = $p->exception_code ?? '';
if ($checkout_error_code === 'vehicle_unavailable' && !$availability_blocked) $checkout_error_code = '';
?>
<main class="reservation booking-thanks payment-status">
    <div class="reservation__shell booking-thanks__shell payment-status__shell">
        <header class="booking-thanks__header">
            <span class="booking-thanks__check payment-status__icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><circle cx="16" cy="16" r="11" stroke="currentColor" stroke-width="2"/><path d="M16 10v7m0 5v-1" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
            <p class="booking-thanks__eyebrow"><?php echo esc_html__('Secure payment', 'echelon'); ?></p>
            <h1><?php echo esc_html($heading); ?></h1>
            <p class="booking-thanks__intro"><?php echo esc_html($message); ?></p>
            <div class="booking-thanks__reference"><span><?php echo esc_html__('Booking reference', 'echelon'); ?></span><strong><?php echo esc_html(get_post_meta($p->reservation_id, '_echelon_reference', true)); ?></strong></div>
        </header>

        <section class="booking-thanks__card" aria-labelledby="payment-status-summary">
            <p class="booking-thanks__eyebrow"><?php echo esc_html__('Your saved booking', 'echelon'); ?></p>
            <h2 id="payment-status-summary"><?php echo esc_html__('Payment details', 'echelon'); ?></h2>
            <dl class="booking-thanks__details booking-thanks__amounts">
                <?php foreach ($payment_lines as $label => $value) : ?>
                    <div><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html($value); ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($payment_terms) : ?><p class="booking-thanks__terms"><?php echo esc_html($payment_terms); ?></p><?php endif; ?>
        </section>

        <?php if (isset($_GET['retry_error']) && !$paid && $p->state === 'unpaid' && $booking_status !== 'cancelled') : ?>
            <p class="payment-status__alert" role="alert"><?php echo esc_html(echelon_payments_checkout_error_message($checkout_error_code)); ?></p>
        <?php endif; ?>

        <nav class="booking-thanks__actions payment-status__actions" aria-label="<?php echo esc_attr(__('Payment and booking actions', 'echelon')); ?>">
            <?php if (!$paid && $p->state === 'unpaid' && !$availability_blocked && $booking_status !== 'cancelled' && echelon_payments_enabled()) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="echelon_payment_retry">
                    <input type="hidden" name="echelon_payment" value="<?php echo esc_attr($p->id); ?>">
                    <input type="hidden" name="key" value="<?php echo esc_attr(echelon_payments_token($p)); ?>">
                    <?php wp_nonce_field('echelon_payment_retry:' . $p->id); ?>
                    <button class="btn btn--primary" type="submit"><?php echo esc_html__('Continue to Stripe', 'echelon'); ?></button>
                </form>
            <?php endif; ?>
            <?php if ($availability_blocked) : ?><a class="btn btn--primary" href="<?php echo esc_url(home_url('/reservation/')); ?>"><?php echo esc_html__('Change car or dates', 'echelon'); ?></a><?php endif; ?>
            <a class="btn btn--outline" href="<?php echo esc_url(echelon_payments_url($p)); ?>"><?php echo esc_html__('Check payment status', 'echelon'); ?></a>
            <a class="btn btn--outline" href="<?php echo esc_url(home_url('/')); ?>"><?php echo esc_html__('Return home', 'echelon'); ?></a>
        </nav>
    </div>
</main>
