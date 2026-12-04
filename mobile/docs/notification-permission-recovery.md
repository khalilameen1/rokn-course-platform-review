# Notification permission recovery

After returning from phone settings, distinguish denied OS permission from a failed account preference write or device registration. Only denied permission calls for another visit to Settings. Manual activation and settings return now share one outcome handler. Independent source review accepted this unit; the final runtime gate remains pending.

## Reference and reuse

Rocket.Chat separates device permission from server push availability in [its notification troubleshooting saga](https://raw.githubusercontent.com/RocketChat/Rocket.Chat.ReactNative/f505f82d7bd152c5325b70b42c3c68053a7fa9fd/app/sagas/troubleshootingNotification.ts). [Its device settings component](https://raw.githubusercontent.com/RocketChat/Rocket.Chat.ReactNative/f505f82d7bd152c5325b70b42c3c68053a7fa9fd/app/views/PushTroubleshootView/components/DeviceNotificationSettings.tsx) directs users to system settings only when device permission is disabled. [The company reports more than 12 million platform users](https://www.rocket.chat/company/about-us); this is adoption evidence for the platform, not a mobile download count or a performance measurement for this change.

The reference informs the separation of recovery responsibilities. No Rocket.Chat source was copied and no matching primer plus account activation adapter was found. The original Rokn integration reuses the installed Expo notification permission implementation, React Native Linking and AppState, the existing account preference write queue and push registration owner. It adds no dependency, API endpoint, financial operation or second notification delivery system.

## Recovery contract

- `onEnable` resolves false only for OS permission denial and rejects for activation failures. Settings preference storage and remote write failures propagate to the primer after the existing rollback, without a second native alert. The Reels nudge also rejects a failed local write before remote activation and rejects a retired presentation rather than labeling it OS denial. Device registration failure remains a failed activation after the existing compensating disable attempt. A compensation failure never reports successful activation.
- Initial press and a real settings return use the same activation handler. A denied result offers phone settings; a rejected result offers retry; success closes only the presentation that initiated it.
- Settings launch completion is not proof of return. The primer waits for inactive or background followed by active. Repeated active events and repeated presses cannot duplicate the in-flight activation.
- Returning activation uses the existing busy presentation and disables actions while its physical request is pending. Hiding the modal retires presentation authority but cannot cancel OS permission or captured-account settlement. Reopening waits for the old flight to finish, ignores its success or failure for the new presentation, then permits a new explicit activation.
- Failure to launch phone settings has a separate message and a settings-opening retry. A late launch result cannot overwrite activation already started after return.
- The approved layout, welcome artwork, marketing choices and notification audience remain unchanged. Both Settings and Reels use the same primer. Backend `ProfileController` still saves `notifications_status`; `NotificationDeliveryPolicy` separately checks device delivery preference and marketing eligibility. The dashboard notification panel still requires both enabled preference and a registered device before showing phone notifications as enabled. No backend or dashboard edits were needed for this presentation defect.

## Verify the behavior

On Android and iOS deny permission, return from Settings and retry after a registration failure. Check that switching accounts retires the previous request.

[notificationPermissionPrimerRecovery.test.tsx](../__tests__/notificationPermissionPrimerRecovery.test.tsx)
