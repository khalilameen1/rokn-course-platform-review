import {Platform, Share} from 'react-native';
import {shareOnce} from '../src/services/systemActions';

it.each(['ios', 'android'] as const)(
  'hands the URL to %s once with its caption',
  async os => {
    const platform = jest.replaceProperty(Platform, 'OS', os);
    const share = jest
      .spyOn(Share, 'share')
      .mockResolvedValue({action: Share.sharedAction});
    try {
      const link = {message: 'شهادتي على رُكن', url: 'https://rokn.app/c/abc'};
      await shareOnce('certificate:abc', link);
      const payload = share.mock.calls[0][0];
      expect(JSON.stringify(payload).split(link.url)).toHaveLength(2);
      expect(payload.message).toContain(link.message);
      if (os === 'ios') expect(payload.url).toBe(link.url);
    } finally {
      share.mockRestore();
      platform.restore();
    }
  },
);
