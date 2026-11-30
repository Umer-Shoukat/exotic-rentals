<?php

namespace EchelonPaymentsVendor\Stripe\Util;

class EventNotificationTypes
{
    const v2EventMapping = [
        // The beginning of the section generated from our OpenAPI spec
        \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEventNotification::LOOKUP_TYPE => \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEventNotification::class,
        \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterNoMeterFoundEventNotification::LOOKUP_TYPE => \EchelonPaymentsVendor\Stripe\Events\V1BillingMeterNoMeterFoundEventNotification::class,
        \EchelonPaymentsVendor\Stripe\Events\V2CoreEventDestinationPingEventNotification::LOOKUP_TYPE => \EchelonPaymentsVendor\Stripe\Events\V2CoreEventDestinationPingEventNotification::class,
    ];
}
