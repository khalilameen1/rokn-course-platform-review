# Maintain the app landing page

The [landing controller](../app/Http/Controllers/LandingPageController.php) serves the public home page. It reads published store destinations, the welcome offer and dashboard copy. The [Blade view](../resources/views/landing/index.blade.php) owns the page layout.

## Change the download offer

Show the configured Google Play and App Store links. The mobile sticky action uses the store for the current device. Before a store link is available its badge must not lead to a dead page. Keep direct APK downloads off the landing page.

The gift amount comes from the welcome reward rule. Keep its numeral and coin artwork together in Arabic. Check both locales with the offer enabled and disabled. The secondary slogan is a fallback for the search description. The hero uses one visible slogan to leave room for the store badges on small phones.

## Edit the lesson preview

Edit the [player](../resources/views/landing/partials/player-preview.blade.php), [chat example](../resources/views/landing/partials/chat-demo.blade.php) and [styles](../public/css/landing.css). The player shows how a student asks a question during a reel. The exchange is a fixed example. The send action takes the visitor to the store badges.

Keep the portrait frame clipped. A scrollable frame can move when focus returns from the chat and leave the top of the reel offscreen. With reduced motion the full lesson should be readable immediately. With JavaScript disabled visitors can still reach the store links.

The download layout follows [Locket](https://locket.camera/). The motion reference is [Ben Marriott’s geometric lesson](https://imgur.com/QOKGyDP). See the [artwork sources](../resources/design/landing-image-prompts.md), [Lucide license](../resources/legal/frontend/LUCIDE-ICONS.txt) and [store badge usage](../resources/legal/frontend/STORE-BADGES.md). The sample lesson uses [Google Analytics’ explanation of attribution](https://support.google.com/analytics/answer/12958241?hl=en).

## Verify a change

Run these commands from the backend directory in a local or testing environment

```sh
php vendor/bin/phpunit --filter LandingViewTest
php scripts/render-landing-preview.php
php -S 127.0.0.1:4178 -t public scripts/serve-landing-preview.php
```

At a width of 320 px check both languages for clipped text and horizontal scrolling. Open the chat using the keyboard, dismiss it with Escape and check where focus returns. Repeat with a configured store destination and with both stores unavailable.
