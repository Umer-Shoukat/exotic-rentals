<?php

namespace EchelonPaymentsVendor\Stripe\Util;

class EventTypes
{
    const v2EventMapping = [
        // The beginning of the section generated from our OpenAPI spec
        \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEvent::LOOKUP_TYPE => \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEvent::class,
        \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterNoMeterFoundEvent::LOOKUP_TYPE => \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterNoMeterFoundEvent::class,
        \EchelonPaymentsVendor\Stripe\Events\V2CoreEventDestinationPingEvent::LOOKUP_TYPE => \EchelonPaymentsVendor\Stripe\Events\V2CoreEventDestinationPingEvent::class,
    ];
}
