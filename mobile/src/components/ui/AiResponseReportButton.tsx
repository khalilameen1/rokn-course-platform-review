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

export const AiResponseReportButton = ({
  target,
  beforeFollow,
}: {
  target: AiReportTarget;
  beforeFollow?: () => void;
}) => {
  const [sending, setSending] = useState(false);
  const [receipt, setReceipt] = useState<ReportReceipt | null>(null);
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);
  const flight = useRef(false);
  const report = async () => {
    if (flight.current || !mounted.current) return;
    flight.current = true;
    setSending(true);
    try {
      const caseId = await reportAiResponse(target);
      if (mounted.current) setReceipt({caseId});
    } catch {
      flight.current = false;
      if (mounted.current) Alert.alert('لم يصل البلاغ', learnerCopy.retry);
    } finally {
      if (mounted.current) setSending(false);
    }
  };
  if (receipt)
    return <AcceptedReport receipt={receipt} beforeFollow={beforeFollow} />;
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel="الإبلاغ عن رد الذكاء الاصطناعي"
      accessibilityState={{disabled: sending, busy: sending}}
      disabled={sending}
      style={styles.button}
      onPress={() =>
        Alert.alert('الإبلاغ عن الرد', 'سنرسل هذا الرد إلى فريق ركن لمراجعته', [
          {text: 'إلغاء', style: 'cancel'},
          {text: 'إرسال البلاغ', onPress: () => void report()},
        ])
      }>
      <Text style={styles.label}>
        {sending ? 'جارٍ الإبلاغ' : 'الإبلاغ عن الرد'}
      </Text>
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
