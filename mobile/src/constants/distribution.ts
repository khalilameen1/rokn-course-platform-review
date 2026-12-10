import {Platform} from 'react-native';

export type DistributionChannel = 'direct' | 'play' | 'appstore';

export type DistributionCapabilities = {
  canRedeemCourseAccessCode: boolean;
  canRecoverStoreReceipts: boolean;
};

/**
 * Keep access redemption independent from checkout.
 *
 * Course grant redemption is shared by both mobile platforms. Wallet/native
 * receipt compatibility remains distribution-aware. These capabilities describe
 * the implemented product, not proof of approval for an external-payment or
 * grant-unlock flow in any store region; see the release parity notes.
 */
export const getDistributionCapabilities = (
  channel: DistributionChannel,
): DistributionCapabilities => ({
  canRedeemCourseAccessCode: ['direct', 'play', 'appstore'].includes(channel),
  canRecoverStoreReceipts: channel === 'play' || channel === 'appstore',
});

const configuredChannel = process.env.EXPO_PUBLIC_DISTRIBUTION_CHANNEL;

export const DISTRIBUTION_CHANNEL: DistributionChannel =
  configuredChannel === 'direct' ||
  configuredChannel === 'appstore' ||
  configuredChannel === 'play'
    ? configuredChannel
    : Platform.OS === 'ios'
    ? 'appstore'
    : 'play';

export const IS_PLAY_DISTRIBUTION = DISTRIBUTION_CHANNEL === 'play';
export const IS_APP_STORE_DISTRIBUTION = DISTRIBUTION_CHANNEL === 'appstore';

const distributionCapabilities =
  getDistributionCapabilities(DISTRIBUTION_CHANNEL);

export const CAN_RECOVER_STORE_RECEIPTS =
  distributionCapabilities.canRecoverStoreReceipts;

export const CAN_REDEEM_COURSE_ACCESS_CODE =
  distributionCapabilities.canRedeemCourseAccessCode;
