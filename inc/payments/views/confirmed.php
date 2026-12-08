<?php
/** Verified, confirmed bookings only. Financial figures come from the saved payment. */
if (!defined('ABSPATH')) exit;

$details = echelon_reservation_email_details($p->reservation_id);
$reference = get_post_meta($p->reservation_id, '_echelon_reference', true);
$payment_lines = echelon_payments_terms_lines($p);
$terms_label = __('Payment terms', 'echelon');
$payment_terms = $payment_lines[$terms_label] ?? '';
unset($payment_lines[$terms_label]);
// Older payments have no service-specific quote; do not reinterpret their terms.
if (!$payment_lines) {
    $payment_lines[__('Checkout payment', 'echelon')] = strtoupper($p->currency) . ' ' . number_format($p->amount / 100, 2);
    $payment_lines[__('Amount received', 'echelon')] = strtoupper($p->currency) . ' ' . number_format($p->received_amount / 100, 2);
}
$booking_labels = [__('Service', 'echelon'), __('Duration', 'echelon'), __('Trip Type', 'echelon'), __('Occasion', 'echelon'), __('Options', 'echelon')];
$schedule = [];
foreach (['pickup' => __('Pick-up', 'echelon'), 'return' => __('Return', 'echelon')] as $key => $label) {
    $date = echelon_parse_reservation_datetime(
        get_post_meta($p->reservation_id, '_echelon_' . $key . '_date', true),
        get_post_meta($p->reservation_id, '_echelon_' . $key . '_time', true)
    );
    $schedule[$label] = [
        'date' => $date ? wp_date('M j, Y · g:i a', $date->getTimestamp(), wp_timezone()) : __('Please confirm with our concierge', 'echelon'),
        'location' => $details[$label] ?? '',
    ];
}
?>
<main class="reservation booking-thanks">
    <div class="reservation__shell booking-thanks__shell">
        <header class="booking-thanks__header">
            <span class="booking-thanks__check" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><path d="m8 16 5.5 5.5L24 11" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <p class="booking-thanks__eyebrow"><?php echo esc_html__('Payment received · Booking confirmed', 'echelon'); ?></p>
            <h1><?php echo esc_html__('Thank you. Your journey is booked.', 'echelon'); ?></h1>
            <p class="booking-thanks__intro"><?php echo esc_html__('Your vehicle is reserved. Our concierge will contact you using the details you provided to coordinate your booking.', 'echelon'); ?></p>
            <div class="booking-thanks__reference"><span><?php echo esc_html__('Booking reference', 'echelon'); ?></span><strong><?php echo esc_html($reference); ?></strong></div>
        </header>

        <div class="booking-thanks__grid">
            <section class="booking-thanks__card" aria-labelledby="thanks-reservation-title">
                <p class="booking-thanks__eyebrow"><?php echo esc_html__('Your reservation', 'echelon'); ?></p>
                <h2 id="thanks-reservation-title"><?php echo esc_html($details[__('Vehicle', 'echelon')] ?? __('Your vehicle', 'echelon')); ?></h2>
                <dl class="booking-thanks__details">
                    <?php foreach ($booking_labels as $label) : if (empty($details[$label])) continue; ?>
                        <div><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html($details[$label]); ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <div class="booking-thanks__schedule">
                    <?php foreach ($schedule as $label => $stop) : ?>
                        <div><h3><?php echo esc_html($label); ?></h3><p><?php echo esc_html($stop['date']); ?></p><?php if ($stop['location']) : ?><span><?php echo esc_html($stop['location']); ?></span><?php endif; ?></div>
                    <?php endforeach; ?>
                </div>
                <p class="booking-thanks__muted"><?php echo esc_html(sprintf(__('Booking time zone: %s', 'echelon'), wp_timezone()->getName())); ?></p>
            </section>

            <section class="booking-thanks__card" aria-labelledby="thanks-payment-title">
                <p class="booking-thanks__eyebrow"><?php echo esc_html__('Payment summary', 'echelon'); ?></p>
                <h2 id="thanks-payment-title"><?php echo esc_html__('Payment received', 'echelon'); ?></h2>
                <dl class="booking-thanks__details booking-thanks__amounts">
                    <?php foreach ($payment_lines as $label => $value) : ?>
                        <div<?php echo $label === __('Amount received', 'echelon') ? ' class="booking-thanks__received"' : ''; ?>><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html($value); ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <?php if ($payment_terms) : ?><p class="booking-thanks__terms"><?php echo esc_html($payment_terms); ?></p><?php endif; ?>
            </section>
        </div>

        <section class="booking-thanks__next" aria-labelledby="thanks-next-title">
            <p class="booking-thanks__eyebrow"><?php echo esc_html__('You’re all set', 'echelon'); ?></p>
            <h2 id="thanks-next-title"><?php echo esc_html__('What happens next', 'echelon'); ?></h2>
            <ol>
                <li><span aria-hidden="true">01</span><div><h3><?php echo esc_html__('Keep your reference', 'echelon'); ?></h3><p><?php echo esc_html__('Save your booking reference and use it whenever you contact us about your reservation.', 'echelon'); ?></p></div></li>
                <li><span aria-hidden="true">02</span><div><h3><?php echo esc_html__('Connect with your concierge', 'echelon'); ?></h3><p><?php echo esc_html__('Our team will contact you to coordinate the arrangements and answer any questions.', 'echelon'); ?></p></div></li>
                <li><span aria-hidden="true">03</span><div><h3><?php echo esc_html__('Prepare for your journey', 'echelon'); ?></h3><p><?php echo esc_html__('Review your dates and locations above. Your concierge will explain any preparation and remaining payment arrangements.', 'echelon'); ?></p></div></li>
            </ol>
        </section>
        <footer class="booking-thanks__footer">
            <div><h2><?php echo esc_html__('Need help with your booking?', 'echelon'); ?></h2><p><?php echo esc_html__('Contact our team and include your booking reference.', 'echelon'); ?></p></div>
            <div class="booking-thanks__actions"><a class="btn btn--primary" href="<?php echo esc_url(home_url('/contact/')); ?>"><?php echo esc_html__('Contact concierge', 'echelon'); ?></a><a class="btn btn--outline" href="<?php echo esc_url(home_url('/')); ?>"><?php echo esc_html__('Return home', 'echelon'); ?></a></div>
        </footer>
    </div>
</main>
