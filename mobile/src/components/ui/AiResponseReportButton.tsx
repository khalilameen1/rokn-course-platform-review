import Flag from 'lucide-react-native/icons/flag';
import React, {useEffect, useRef, useState} from 'react';
import {Alert, Pressable, StyleSheet, Text, View} from 'react-native';
import {
  reportAiResponse,
  type AiReportTarget,
} from '../../services/aiReporting';
import {useNavigation} from '@react-navigation/native';
import type {RootNavigation} from '../../navigation/types';
import {Palette, Type} from '../../constants/designSystem';
import {learnerCopy} from '../../constants/learnerCopy';

type ReportReceipt = {caseId: string | null};

function AcceptedReport({
  receipt,
  beforeFollow,
}: {
  receipt: ReportReceipt;
  beforeFollow?: () => void;
}) {
  const navigation = useNavigation<RootNavigation>();
  return (
    <View>
      <Text accessibilityLiveRegion="polite" style={styles.label}>
        وصل بلاغك
      </Text>
      <Pressable
        accessibilityRole="button"
        style={styles.button}
        onPress={() => {
          beforeFollow?.();
          navigation.navigate(
            'Feedback',
            receipt.caseId ? {caseId: receipt.caseId} : undefined,
          );
        }}>
        <Text style={styles.followLabel}>
          {receipt.caseId ? 'تابع البلاغ' : 'طلبات الدعم'}
        </Text>
      </Pressable>
    </View>
  );
}

function useAiResponseReports() {
  const mounted = useRef(true);
  const targets = useRef(new Set<string>());
  const [receipts, setReceipts] = useState<Record<string, ReportReceipt>>({});
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  function confirm(target: AiReportTarget) {
    const key = JSON.stringify(target);
    const send = async () => {
      if (!mounted.current || targets.current.has(key)) return;
      targets.current.add(key);
      try {
        const caseId = await reportAiResponse(target);
        if (mounted.current)
          setReceipts(previous => ({...previous, [key]: {caseId}}));
      } catch {
        targets.current.delete(key);
        if (mounted.current) Alert.alert('لم يصل البلاغ', learnerCopy.retry);
      }
    };
    if (!targets.current.has(key)) {
      Alert.alert('إبلاغ', 'سنرسل المحتوى إلى فريق ركن لمراجعته', [
        {text: 'إلغاء', style: 'cancel'},
        {text: 'إرسال البلاغ', onPress: send},
      ]);
    }
  }
  return {
    confirm,
    receiptFor: (target: AiReportTarget) => receipts[JSON.stringify(target)],
  };
}

export const AiResponseReportButton = ({
  target,
  beforeFollow,
}: {
  target: AiReportTarget;
  beforeFollow?: () => void;
}) => {
  const reports = useAiResponseReports();
  const receipt = reports.receiptFor(target);
  return receipt ? (
    <AcceptedReport receipt={receipt} beforeFollow={beforeFollow} />
  ) : (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel="الإبلاغ عن التقرير"
      style={styles.button}
      onPress={() => reports.confirm(target)}>
      <Flag size={18} color={Palette.textMuted} accessible={false} />
    </Pressable>
  );
};

const styles = StyleSheet.create({
  button: {
    minHeight: 48,
    minWidth: 48,
    justifyContent: 'center',
    alignSelf: 'flex-start',
    paddingHorizontal: 8,
  },
  label: {...Type.caption, color: Palette.textMuted},
  followLabel: {...Type.caption, color: Palette.primaryText},
});
