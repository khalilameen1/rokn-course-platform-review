import bitrates from './contracts/playback_bitrates_kbps.json';

type Resolution = keyof typeof bitrates;
export type VideoQuality = 'auto' | Resolution;

export const resolutions = Object.keys(bitrates) as Resolution[];
export const playbackBitratesKbps = {auto: undefined, ...bitrates};

export const isVideoQuality = (value: string): value is VideoQuality =>
  value === 'auto' || Object.prototype.hasOwnProperty.call(bitrates, value);

const dataSaverQuality: VideoQuality = '360p';

export const profileVideoQuality = (preference: string): string =>
  preference === 'data_saver' ? dataSaverQuality : preference;

export const restoreDeviceVideoQuality = (
  profileQuality: string,
  devicePreference: unknown,
): string =>
  devicePreference === 'data_saver' && profileQuality === dataSaverQuality
    ? devicePreference
    : profileQuality;

export const isStoredQuality = (value: string): boolean =>
  value === 'data_saver' || isVideoQuality(value);
