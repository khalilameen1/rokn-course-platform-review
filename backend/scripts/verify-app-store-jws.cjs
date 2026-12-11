const {createHash, X509Certificate} = require('node:crypto');
const {readFileSync} = require('node:fs');
const {Environment, SignedDataVerifier, VerificationStatus} = require('@apple/app-store-server-library');

// Older receipts can explicitly encode a missing account token. Verify the original
// signed bytes before returning the account-binding error used by course checkout.
class UnboundTransactionVerifier extends SignedDataVerifier {
    verifyJWT(jws, validator, signedDate) {
        return super.verifyJWT(jws, {
            validate: claims => claims?.appAccountToken === null
                && validator.validate({...claims, appAccountToken: undefined}),
        }, signedDate);
    }
}

async function verify({jws, kind, bundleId, appId, pins}) {
    const parts = jws.split('.');
    if (parts.length !== 3) return {error: 'apple_transaction_signature_invalid'};
    const decode = part => JSON.parse(Buffer.from(part, 'base64url').toString('utf8'));
    const {alg, x5c} = decode(parts[0]);
    if (alg !== 'ES256' || !Array.isArray(x5c) || x5c.length !== 3)
        return {error: 'apple_transaction_signature_invalid'};
    const chain = x5c.map(value => Buffer.from(value, 'base64'));
    const root = chain[2];
    if (!pins.includes(createHash('sha256').update(root).digest('hex')))
        return {error: 'apple_certificate_root_untrusted'};

    // Preserve the receipt gateway's current-validity requirement in addition
    // to Apple's verification of certificate validity at the signing date.
    const now = Date.now();
    if (chain.some(der => {
        const cert = new X509Certificate(der);
        return Date.parse(cert.validFrom) > now || Date.parse(cert.validTo) < now;
    })) return {error: 'apple_certificate_expired_or_not_yet_valid'};

    const payload = decode(parts[1]);
    const notification = kind === 'notification';
    const environment = notification ? payload.data?.environment : payload.environment;
    // LocalTesting and Xcode intentionally bypass signature checks in Apple's library.
    if (environment !== Environment.SANDBOX && environment !== Environment.PRODUCTION)
        return {error: 'store_purchase_environment_invalid'};
    if (!bundleId || (environment === Environment.PRODUCTION && !(Number.isSafeInteger(appId) && appId > 0)))
        return {error: 'apple_verification_not_configured'};
    const unbound = !notification && payload.appAccountToken === null;
    const Verifier = unbound ? UnboundTransactionVerifier : SignedDataVerifier;
    const verifier = new Verifier([root], false, environment, bundleId, appId);
    try {
        const claims = notification ? await verifier.verifyAndDecodeNotification(jws)
            : await verifier.verifyAndDecodeTransaction(jws);
        return unbound ? {error: 'store_account_mismatch'} : {claims};
    } catch (error) {
        if (error.status === VerificationStatus.INVALID_APP_IDENTIFIER)
            return {error: notification ? 'apple_notification_bundle_mismatch' : 'store_product_mismatch'};
        return {error: 'apple_transaction_signature_invalid'};
    }
}

verify(JSON.parse(readFileSync(0, 'utf8'))).then(
    result => process.stdout.write(JSON.stringify(result)),
    () => process.stdout.write(JSON.stringify({error: 'apple_transaction_signature_invalid'})),
);
