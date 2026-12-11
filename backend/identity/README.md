# Student sign-in

The optional student realm handles the existing Google button. The app still uses Rokn’s browser start URL, single-use completion code and PKCE verifier. Rokn matches the immutable Google subject to its existing student before issuing a device session. The imported realm accepts only Google accounts with verified email. It maps that upstream email and subject to ID token claims. Do not substitute a mutable realm email, username or display name in those claims.

## Local setup

1. Set `STUDENT_KEYCLOAK_CLIENT_SECRET` to a generated server secret. Set `STUDENT_GOOGLE_CLIENT_ID` and `STUDENT_GOOGLE_CLIENT_SECRET` to a Google web OAuth client. Use the same Google project and account identity namespace as the app.
2. Set `STUDENT_KEYCLOAK_CALLBACK` to the API's exact `/api/v1/social-auth/google/callback` URL. Set `STUDENT_KEYCLOAK_LOGOUT_CALLBACK` to the API’s `/api/v1/social-auth/broker/logout` URL reachable from the Keycloak container. For an existing realm set this as the client’s **Backchannel logout URL** and enable **Backchannel logout session required**. Register `http://127.0.0.1:18183/realms/rokn-students/broker/google/endpoint` on the local Google test client.
3. Run `docker compose up -d` here. The published port is loopback-only. The import runs when the realm does not already exist.
4. Apply the backend migrations. Set `STUDENT_KEYCLOAK_PROVIDERS=google`, `STUDENT_KEYCLOAK_ISSUER=http://127.0.0.1:18183/realms/rokn-students`, `STUDENT_KEYCLOAK_CLIENT_ID=rokn-learning` and the matching client secret in the local API. A real phone or emulator needs a trusted HTTPS address reachable by both the browser and the API. Loopback in a phone browser points to the phone.
5. Open a course while signed out and sign in with its existing Google button. Confirm the original student still owns their courses. Exercise reauthentication and account deletion against a disposable learner.

The realm’s service account can remove a student from this dedicated realm when they delete their Rokn account. The API requests the `kc-admin-api` scope only for that server-to-server operation. Keep the signing realm, client secret and service account entirely separate from employee login. Keep erasure credentials available if new broker logins are disabled. Switching realm URLs is an identity migration.

The API falls back to the existing Google driver at the start of a login when discovery is unavailable and direct Google credentials are configured. An attempt that already opened a provider completes with that same provider or returns a retry. Apple continues to use its native nonce and grant revocation. Facebook and TikTok retain their existing identity checks.

Ending a broker session in the Keycloak Account Console revokes its Rokn access and refresh tokens. Other devices and native Apple sessions remain independent.
