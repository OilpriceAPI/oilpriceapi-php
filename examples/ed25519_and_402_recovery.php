<?php

declare(strict_types=1);

/**
 * Standalone Ed25519 offline verification, online fallback, proactive billing
 * warnings, and self-serve HTTP 402 recovery example.
 *
 * Run with:
 *   export OILPRICEAPI_KEY="your-api-key"
 *   php examples/ed25519_and_402_recovery.php
 */

require __DIR__ . '/../vendor/autoload.php';

use OilPriceAPI\BillingWarning;
use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\Exception\PaymentRequiredException;
use OilPriceAPI\SignatureVerifier;

$client = new Client(
    apiKey: getenv('OILPRICEAPI_KEY') ?: null,
    onBillingWarning: static function (BillingWarning $warning): void {
        // Alert your operations channel before an account loses access.
        fwrite(STDERR, sprintf(
            "[billing-warning] status=%s action=%s path=%s\n",
            $warning->status,
            $warning->actionUrl ?? 'none',
            $warning->path,
        ));
    },
);

try {
    $diesel = $client->getUsDieselPrice('PADD3');
    printf(
        "US Gulf Coast Diesel (%s): %.3f %s (as of %s)\n",
        $diesel->code,
        $diesel->price,
        $diesel->currency,
        $diesel->updatedAt?->format(DATE_ATOM) ?? 'unknown',
    );

    $receipt = $client->getLastSignatureReceipt();
    if ($receipt !== null) {
        // Verifies offline via ext-sodium against /.well-known/jwks.json when
        // available, or falls back to POST /v1/verify when ext-sodium is absent.
        $verified = $client->verifyReceipt($receipt, preferOffline: SignatureVerifier::isSodiumAvailable());

        printf(
            "Attestation: valid=%s method=%s kid=%s sha256=%s verify_url=%s\n",
            $verified->verified === true ? 'true' : 'false',
            $verified->verificationMethod ?? 'unknown',
            $verified->keyId,
            $verified->contentSha256,
            $verified->verifyUrl ?? 'none',
        );
    } else {
        echo "Response was not signed (Ed25519 signing is emitted on eligible accounts).\n";
    }
} catch (PaymentRequiredException $error) {
    fwrite(STDERR, sprintf("HTTP 402 Payment Required: %s\n", $error->getMessage()));

    if ($error->getCheckoutUrl() !== null) {
        fwrite(STDERR, sprintf("  Direct checkout: %s\n", $error->getCheckoutUrl()));
    }
    if ($error->getCreditPackCheckoutUrl() !== null) {
        fwrite(STDERR, sprintf("  Credit pack checkout: %s\n", $error->getCreditPackCheckoutUrl()));
    }
    if ($error->getPortalUrl() !== null) {
        fwrite(STDERR, sprintf("  Billing portal: %s\n", $error->getPortalUrl()));
    }
    exit(1);
} catch (ApiException $error) {
    fwrite(STDERR, sprintf("API error (HTTP %d): %s\n", $error->statusCode, $error->getMessage()));
    exit(1);
}
