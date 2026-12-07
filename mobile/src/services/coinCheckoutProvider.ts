import {strictCallbackParams} from './callbackQuery';
import {AppState, Linking, NativeModules, Platform} from 'react-native';
import {isCoursePaymentUrl} from './coursePaymentUrl';

type CheckoutNativeModule = {
  openBrowser?: (url: string) => Promise<void>;
};

export type CoinCheckoutCallback = {
  valid: boolean;
  status?: string;
  orderRef?: string;
  coins: number;
};

const nativeCheckout = NativeModules.RoknCheckout as
  | CheckoutNativeModule
  | undefined;

/** Returning without a provider callback means reconcile, not cancel.
 * Listeners are installed before launch; cold starts use the durable order. */
export const openCourseBrowserCheckoutSurface = (
  url: string,
  orderRef: string,
): Promise<string> => {
  if (!isCoursePaymentUrl(url))
    return Promise.reject(new Error('PAYMENT_URL_INVALID'));
  if (
    Platform.OS !== 'ios' &&
    (Platform.OS !== 'android' || !nativeCheckout?.openBrowser)
  ) {
    return Promise.reject(new Error('CHECKOUT_BROWSER_UNAVAILABLE'));
  }
  // iOS hands HTTPS to the user's default browser. Keep Android's approved
  // Chrome-first launcher; neither path presents a WebView or auth-session UI.
  const launchBrowser = async () => {
    if (Platform.OS === 'ios') await Linking.openURL(url);
    else await nativeCheckout!.openBrowser!(url);
  };
  return new Promise((resolve, reject) => {
    let backgrounded = false;
    let finished = false;
    const finish = (value: string, error?: unknown) => {
      if (finished) return;
      finished = true;
      clearTimeout(timeout);
      links.remove();
      states.remove();
      if (error) reject(error);
      else resolve(value);
    };
    const links = Linking.addEventListener('url', event => {
      const callback = parseCoinCheckoutCallback(event.url);
      if (callback.valid && callback.orderRef === orderRef) finish(event.url);
    });
    const states = AppState.addEventListener('change', state => {
      if (state !== 'active') backgrounded = true;
      else if (backgrounded) finish('');
    });
    const timeout = setTimeout(() => finish(''), 30 * 60 * 1000);
    void launchBrowser().catch(error => finish('', error));
  });
};

export const parseCoinCheckoutCallback = (
  value: string,
): CoinCheckoutCallback => {
  try {
    const callback = String(value || '').trim();
    const match = callback.match(/^rokn:\/\/payment-result(?:\?([^#]*))?$/i);
    if (!match) return {valid: false, coins: 0};

    const params = strictCallbackParams(match[1] || '');
    const keys = new Set<string>();
    for (const [key] of params) {
      if (!key) continue;
      if (keys.has(key)) return {valid: false, coins: 0};
      keys.add(key);
    }

    const status = params.get('status')?.toLowerCase();
    const orderRef = params.get('order_ref') || '';
    const coins = Number(params.get('coins') || 0);
    if (
      !['success', 'pending', 'failed'].includes(status || '') ||
      !/^[a-zA-Z0-9_-]{8,100}$/.test(orderRef) ||
      !Number.isSafeInteger(coins) ||
      coins < 0
    ) {
      return {valid: false, coins: 0};
    }
    return {valid: true, status, orderRef, coins};
  } catch {
    return {valid: false, coins: 0};
  }
};
