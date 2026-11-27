import {Platform} from 'react-native';
import * as Notifications from 'expo-notifications';
import {BrandColors} from '../constants/brandTokens';

const PUSH_CHANNELS = {
  updates: 'rokn-updates',
  learning: 'rokn-learning',
  offers: 'rokn-offers',
} as const;

let channelPreparation: Promise<void> | undefined;

export const configureNotificationPresentation = () => {
  Notifications.setNotificationHandler({
    handleNotification: async () => ({
      shouldPlaySound: false,
      shouldSetBadge: false,
      shouldShowBanner: true,
      shouldShowList: true,
    }),
  });
};

export const prepareNotificationChannels = async () => {
  if (Platform.OS !== 'android') return;
  channelPreparation ??= Promise.all([
    Notifications.setNotificationChannelAsync(PUSH_CHANNELS.updates, {
      name: 'تحديثات الحساب',
      description: 'نتائج المشاريع والشهادات وحركة الرصيد',
      importance: Notifications.AndroidImportance.DEFAULT,
      vibrationPattern: [0, 160],
      lightColor: BrandColors.primary,
    }),
    Notifications.setNotificationChannelAsync(PUSH_CHANNELS.learning, {
      name: 'تذكيرات التعلّم',
      description: 'تذكيرات هادئة مرتبطة بمكانك داخل الكورس',
      importance: Notifications.AndroidImportance.DEFAULT,
      vibrationPattern: [0, 160],
      lightColor: BrandColors.primary,
    }),
    Notifications.setNotificationChannelAsync(PUSH_CHANNELS.offers, {
      name: 'عروض ركن',
      description: 'الكورسات الجديدة وعروض الرصيد التي اخترت استقبالها',
      importance: Notifications.AndroidImportance.DEFAULT,
      vibrationPattern: [0, 160],
      lightColor: BrandColors.primary,
    }),
  ])
    .then(() => undefined)
    .finally(() => {
      channelPreparation = undefined;
    });
  return channelPreparation;
};

// Session prompt guard adapted from bluesky-social/social-app (MIT).
// Reuse active OS prompts. Read native settings again on every explicit attempt.
let deniedThisSession = false;
let permissionRequest:
  | ReturnType<typeof Notifications.requestPermissionsAsync>
  | undefined;

/** Prepare Android channels before Expo opens the runtime permission prompt. */
export const resolveNotificationPermission = async ({
  requestPermission,
  ownsRequest,
  assertPreparation,
}: {
  requestPermission: boolean;
  ownsRequest: () => boolean;
  assertPreparation?: () => void;
}) => {
  const current = await Notifications.getPermissionsAsync();
  if (!ownsRequest()) return false;
  assertPreparation?.();
  if (current.granted || current.status === 'granted') {
    deniedThisSession = false;
    return true;
  }
  if (!requestPermission || !current.canAskAgain || deniedThisSession)
    return false;

  await prepareNotificationChannels();
  if (!ownsRequest()) return false;
  assertPreparation?.();
  if (deniedThisSession) return false;
  permissionRequest ??= Notifications.requestPermissionsAsync()
    .then(permission => {
      deniedThisSession = permission.status === 'denied';
      return permission;
    })
    .finally(() => {
      permissionRequest = undefined;
    });
  const requested = await permissionRequest;
  return ownsRequest() && (requested.granted || requested.status === 'granted');
};
