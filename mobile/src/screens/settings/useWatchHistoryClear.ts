import {useCallback, useRef, useState} from 'react';
import {Alert} from 'react-native';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  extractApiToken,
} from '../../services/accountStorage';
import {clearLocalWatchHistory} from '../../services/courseLearningApi';
import {requestWatchHistoryClear} from '../../services/pendingAccountWrites';
import {serverNowMs} from '../../utils/serverClock';
import {learnerCopy} from '../../constants/learnerCopy';

export function useWatchHistoryClear(
  userData: unknown,
  confirmationOwnerRef: React.RefObject<object | null>,
) {
  const [historyNotice, setHistoryNotice] = useState('');
  const noticeTimer = useRef<ReturnType<typeof setTimeout> | undefined>(
    undefined,
  );
  const clearHistoryNotice = useCallback(() => {
    clearTimeout(noticeTimer.current);
    setHistoryNotice('');
  }, []);

  const confirmClearWatchHistory = () => {
    const owner = confirmationOwnerRef.current;
    if (!owner) return;
    // Capture at display time. Confirmation must never acquire a replacement
    // account merely because its native dialog outlived the original screen.
    const boundaryFlight = captureAccountSessionBoundary().then(
      boundary => ({boundary}),
      (error: unknown) => ({error}),
    );
    let confirmed = false;
    Alert.alert(
      'مسح سجل المشاهدة',
      'سنمسح آخر ما شاهدته فقط\nويبقى تقدمك وشهاداتك محفوظة',
      [
        {text: 'إلغاء', style: 'cancel'},
        {
          text: 'مسح السجل',
          style: 'destructive',
          onPress: async () => {
            if (confirmed || confirmationOwnerRef.current !== owner) return;
            confirmed = true;
            try {
              const captured = await boundaryFlight;
              if (confirmationOwnerRef.current !== owner) return;
              if ('error' in captured) throw captured.error;
              const boundary = captured.boundary;
              assertAccountSessionBoundary(boundary);
              const throughMs = Math.floor(serverNowMs());
              await clearLocalWatchHistory(boundary, throughMs);
              assertAccountSessionBoundary(boundary);
              let serverSynced = true;
              if (extractApiToken(userData)) {
                try {
                  // Sent now, or kept in the account-write outbox for replay.
                  serverSynced = await requestWatchHistoryClear(
                    boundary,
                    throughMs,
                  );
                } catch {
                  // Neither the server nor the device kept the deletion.
                  assertAccountSessionBoundary(boundary);
                  Alert.alert(
                    'لم يكتمل المسح',
                    `تعذّر حفظ طلب المسح على الجهاز\n${learnerCopy.retry} لما الاتصال يرجع`,
                  );
                  return;
                }
              }
              if (confirmationOwnerRef.current !== owner) return;
              clearTimeout(noticeTimer.current);
              setHistoryNotice(
                serverSynced
                  ? 'تم مسح سجل المشاهدة'
                  : 'اتمسح من الجهاز وهتتم المزامنة لما الاتصال يرجع',
              );
              noticeTimer.current = setTimeout(
                () => setHistoryNotice(''),
                5000,
              );
            } catch (error) {
              if (
                confirmationOwnerRef.current === owner &&
                !(
                  error instanceof Error &&
                  error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
                )
              ) {
                Alert.alert('لم يكتمل المسح', learnerCopy.retry);
              }
            }
          },
        },
      ],
    );
  };

  return {confirmClearWatchHistory, historyNotice, clearHistoryNotice};
}
