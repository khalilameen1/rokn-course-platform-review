import BottomSheet, {BottomSheetScrollView} from '@gorhom/bottom-sheet';
import {GestureHandlerRootView} from 'react-native-gesture-handler';
import Svg, {Path} from 'react-native-svg';
import React from 'react';
import {Modal, Pressable, StyleSheet, Text, View, useWindowDimensions} from 'react-native';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {useReducedMotion} from '../../hooks/useReducedMotion';
import {Spacing} from '../../constants/designSystem';
import {
  formatArabicDisplayText,
  formatArabicNumber,
  toArabicDigits,
} from '../../constants/arabicFormatting';
import {formatRoknDate, formatRoknRelativeDate} from '../../utils/dateTime';
import {CloseChat} from '../../assets/SVG';
import RoknCoin from '../../components/ui/RoknCoin';
import type {WalletController} from './useWalletController';
import {walletStyles as styles} from './walletStyles';

export const RewardsDetailsSheet = ({
  controller,
}: {
  controller: WalletController;
}) => {
  const {
    walletModal,
    setWalletModal,
    displayedTransactions,
    displayedCoinRules,
    walletStatus,
    refreshWallet,
  } = controller;
  const insets = useSafeAreaInsets();
  const reducedMotion = useReducedMotion();
  const {height} = useWindowDimensions();
  if (walletModal === null) return null;
  return (
    <Modal
      animationType={reducedMotion ? 'none' : 'slide'}
      transparent
      statusBarTranslucent
      visible
      onRequestClose={() => setWalletModal(null)}>
      <GestureHandlerRootView style={styles.breakdownOverlay}>
        <Pressable
          style={StyleSheet.absoluteFill}
          accessible
          accessibilityRole="button"
          accessibilityLabel="إغلاق"
          onPress={() => setWalletModal(null)}
        />
        <BottomSheet
          index={0}
          animateOnMount={false}
          enableDynamicSizing
          maxDynamicContentSize={height * 0.9}
          enablePanDownToClose={false}
          enableContentPanningGesture={false}
          handleComponent={null}
          containerStyle={{width: '100%', maxWidth: 620, alignSelf: 'center'}}
          backgroundStyle={styles.breakdownSurface}>
          <BottomSheetScrollView
            accessibilityViewIsModal
            stickyHeaderIndices={[0]}
            contentContainerStyle={[
              styles.breakdownContent,
              {
                paddingBottom: Math.max(Spacing.xl, insets.bottom + Spacing.md),
                paddingLeft: Math.max(Spacing.xl, insets.left + Spacing.md),
                paddingRight: Math.max(Spacing.xl, insets.right + Spacing.md),
              },
            ]}>
          <View style={styles.breakdownHeading}>
          <View style={styles.breakdownHandle} />
          <View style={styles.sheetHeader}>
            <Text accessibilityRole="header" style={styles.rulesTitle}>
              {walletModal === 'transactions'
                ? 'سجل المكافآت'
                : 'كيف يعمل الرصيد'}
            </Text>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="إغلاق التفاصيل"
              onPress={() => setWalletModal(null)}
              style={styles.sheetClose}>
              <CloseChat width={18} height={18} />
            </Pressable>
          </View>
          </View>
            {walletModal === 'transactions' ? (
              <>
                {displayedTransactions.map(item => (
                  <View key={item.id} style={styles.transactionRow}>
                    <View style={styles.transactionCopy}>
                      <Text style={styles.transactionTitle}>
                        {formatArabicDisplayText(item.title)}
                      </Text>
                      {(item.automatic || item.createdAt > 0) && (
                        <Text style={styles.transactionDate}>
                          {[
                            item.createdAt > 0
                              ? item.automatic
                                ? formatRoknDate(item.createdAt)
                                : toArabicDigits(
                                    formatRoknRelativeDate(item.createdAt),
                                  )
                              : '',
                            item.automatic ? 'أضيفت تلقائيًا' : '',
                          ]
                            .filter(Boolean)
                            .join('  ·  ')}
                        </Text>
                      )}
                    </View>
                    <View style={styles.transactionAmount}>
                      <Text
                        style={[
                          styles.transactionValue,
                          item.amount > 0 && styles.positive,
                        ]}>
                        {`\u2066${
                          item.amount > 0 ? '+' : '−'
                        } ${formatArabicNumber(Math.abs(item.amount))}\u2069`}
                      </Text>
                      <RoknCoin size={18} />
                    </View>
                  </View>
                ))}
                {!displayedTransactions.length && walletStatus !== 'error' && (
                  <Text
                    accessibilityLiveRegion="polite"
                    style={[styles.remoteNote, {textAlign: 'center'}]}>
                    {walletStatus === 'ready'
                      ? 'لا توجد عمليات بعد'
                      : 'جارٍ تحميل السجل'}
                  </Text>
                )}
                {walletStatus === 'error' && (
                  <View
                    style={{alignItems: 'center', gap: 6, paddingVertical: 12}}>
                    <Text
                      accessibilityRole="alert"
                      style={[
                        styles.remoteNote,
                        {paddingVertical: 2, textAlign: 'center'},
                      ]}>
                      {displayedTransactions.length
                        ? 'تعذّر تحديث السجل'
                        : 'تعذّر تحميل السجل'}
                    </Text>
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="إعادة المحاولة"
                      onPress={() => void refreshWallet()}
                      style={{
                        width: 48,
                        height: 48,
                        alignItems: 'center',
                        justifyContent: 'center',
                        borderRadius: 24,
                        backgroundColor: '#1c2532',
                      }}>
                      <Svg width={21} height={21} viewBox="0 0 24 24">
                        <Path
                          d="M20 8a8 8 0 1 0 .2 7M20 3v5h-5"
                          fill="none"
                          stroke="#edf4ff"
                          strokeWidth={1.8}
                          strokeLinecap="round"
                          strokeLinejoin="round"
                        />
                      </Svg>
                    </Pressable>
                  </View>
                )}
              </>
            ) : (
              <>
                {displayedCoinRules.map((rule, index) => (
                  <Text key={`${index}-${rule}`} style={styles.rulesIntro}>
                    {formatArabicDisplayText(rule)}
                  </Text>
                ))}
              </>
            )}
          </BottomSheetScrollView>
        </BottomSheet>
      </GestureHandlerRootView>
    </Modal>
  );
};
