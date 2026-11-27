import {useId, useLayoutEffect, useMemo, useState} from 'react';
import {NativeModules, Platform} from 'react-native';
import {reportBackgroundWriteFailure} from '../../services/backgroundFailure';

type CaptureModule = {
  setProtected(owner: string, enabled: boolean): Promise<boolean>;
};

const reportFailure = reportBackgroundWriteFailure('reels_capture_protection');

export const useReelsCaptureProtection = (containsPaidReels: boolean) => {
  const required = Platform.OS === 'android' && containsPaidReels;
  const owner = useId();
  const [attempt, setAttempt] = useState(0);
  const request = useMemo(
    () => (required ? {owner: `${owner}:${attempt}`} : null),
    [attempt, owner, required],
  );
  const [result, setResult] = useState<{
    request: NonNullable<typeof request>;
    ready: boolean;
  } | null>(null);

  useLayoutEffect(() => {
    if (!request) return;
    const bridge: CaptureModule | undefined = NativeModules.RoknPlaybackCapture;
    let current = true;
    const enable = async () => {
      try {
        if (!(await bridge?.setProtected(request.owner, true))) {
          throw new Error('CAPTURE_PROTECTION_UNAVAILABLE');
        }
        if (current) setResult({request, ready: true});
      } catch (error) {
        if (!current) return;
        reportFailure(error);
        setResult({request, ready: false});
      }
    };
    void enable();
    return () => {
      current = false;
      void bridge?.setProtected(request.owner, false).catch(reportFailure);
    };
  }, [request]);

  return {
    ready: !request || (result?.request === request && result.ready),
    failed: Boolean(request && result?.request === request && !result.ready),
    retry: () => setAttempt(value => value + 1),
  };
};
