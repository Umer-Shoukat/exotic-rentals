<?php

namespace EchelonPaymentsVendor\Stripe\Exception\OAuth;

/**
 * Implements properties and methods common to all (non-SPL) Stripe OAuth
 * exceptions.
 */
abstract class OAuthErrorException extends \EchelonPaymentsVendor\Stripe\Exception\ApiErrorException
{
    protected function constructErrorObject()
    {
        if (null === $this->jsonBody) {
            return null;
        }
        return \EchelonPaymentsVendor\Stripe\OAuthErrorObject::constructFrom($this->jsonBody);
    }
}
