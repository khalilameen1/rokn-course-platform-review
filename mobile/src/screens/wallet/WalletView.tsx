import React from 'react';
import {useNavigation} from '@react-navigation/native';
import {
  ActivityIndicator,
  Pressable,
  RefreshControl,
  ScrollView,
  Text,
  View,
} from 'react-native';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import type {RootNavigation} from '../../navigation/types';
import {openGuestLogin} from '../../navigation/journeyNavigation';
import {
  Container,
  Content,
  TAB_SCREEN_EDGES,
} from '../../components/containers/Containers';
import {ResponsiveFrame, StatusView} from '../../components/ui/PremiumUI';
import HeaderWithBack from '../../components/view/HeaderWithBack';
import {AccordionArrowDown, SettingsHistoryIcon} from '../../assets/SVG';
import {
  Palette,
  Spacing,
  useResponsiveLayout,
} from '../../constants/designSystem';
import {
  formatArabicNumber,
  formatArabicDisplayText,
} from '../../constants/arabicFormatting';
import {learnerCopy} from '../../constants/learnerCopy';
import {RoknCoinStack} from '../../components/ui/RoknCoin';
import type {WalletController} from './useWalletController';
import {walletStyles as styles} from './walletStyles';
import {RewardsTaskList} from './RewardsTaskList';
import {RewardsDetailsSheet} from './RewardsDetailsSheet';

export const WalletView = ({controller}: {controller: WalletController}) => {
  const navigation = useNavigation<RootNavigation>();
  const insets = useSafeAreaInsets();
  const {width, fontScale} = useResponsiveLayout();
  const stacked = fontScale >= 1.3 && width / fontScale < 360;
  const {
    ownerReady,
    serverSession,
    displayedBalance,
    displayedRewardBalance,
    manualRefreshing,
    refreshWalletManually,
    refreshWallet,
    walletStatus,
    setWalletModal,
  } = controller;
  const rewardAmount =
    displayedBalance === null
      ? '—'
      : formatArabicNumber(displayedRewardBalance);
  const rulesOpen = controller.walletModal === 'rules';
  const scroll = React.useRef<ScrollView | null>(null);
  const ruleY = React.useRef(0);
  const attachScroll = React.useCallback((view: ScrollView | null) => {
    scroll.current = view;
  }, []);
  const header = <HeaderWithBack hasArrow={false} title="مكافآتي" />;
  if (!ownerReady || serverSession === null) {
    return (
      <Container edges={TAB_SCREEN_EDGES} noPadding>
        <Content noPadding>
          <ResponsiveFrame>
            {header}
            {walletStatus === 'error' ? (
              <StatusView
                state="error"
                title="تعذّر تحميل مكافآتك"
                description={learnerCopy.networkRetry}
                actionLabel="إعادة المحاولة"
                onAction={() => void refreshWallet()}
              />
            ) : (
              <>
                <ActivityIndicator color={Palette.primary} />
                <Text
                  style={[
                    styles.remoteNote,
                    {alignSelf: 'stretch', textAlign: 'center'},
                  ]}>
                  جارٍ تحميل مكافآتك
                </Text>
              </>
            )}
          </ResponsiveFrame>
        </Content>
      </Container>
    );
  }
  if (serverSession === false) {
    return (
      <Container edges={TAB_SCREEN_EDGES} noPadding>
        <Content noPadding>
          <ResponsiveFrame>
            {header}
            <StatusView
              actionLabel="تسجيل الدخول"
              onAction={() => openGuestLogin(navigation, {name: 'Wallet'})}
              state="empty"
              title="سجّل دخولك عشان تشوف مكافآتك"
            />
          </ResponsiveFrame>
        </Content>
      </Container>
    );
  }
  return (
    <Container edges={TAB_SCREEN_EDGES} noPadding>
      <Content
        controls={attachScroll}
        noPadding
        refreshControl={
          <RefreshControl
            onRefresh={() => void refreshWalletManually()}
            refreshing={manualRefreshing}
            tintColor={Palette.primary}
          />
        }
        paddingBottom={Math.max(Spacing.xl, insets.bottom + Spacing.md)}>
        <ResponsiveFrame>
          <View style={styles.rewardsHeader}>
            <Text accessibilityRole="header" style={styles.rewardsTitle}>
              مكافآتي
            </Text>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="سجل المكافآت"
              onPress={() => setWalletModal('transactions')}
              style={styles.historyButton}>
              <SettingsHistoryIcon
                width={23}
                height={23}
                stroke={Palette.textMuted}
              />
              <Text style={styles.historyLabel}>السجل</Text>
            </Pressable>
          </View>
          <ScrollView
            horizontal
            alwaysBounceHorizontal={false}
            indicatorStyle="white"
            showsHorizontalScrollIndicator
            style={styles.rewardsHeroViewport}
            contentContainerStyle={styles.rewardsHeroContent}>
            <View style={styles.rewardsHero}>
              <View style={styles.rewardsBalanceCopy}>
                <Text
                  accessibilityLabel="رصيد المكافآت"
                  accessibilityValue={{text: rewardAmount}}
                  accessibilityLiveRegion="polite"
                  numberOfLines={1}
                  style={styles.rewardsBalance}>
                  {rewardAmount}
                </Text>
              </View>
              <RoknCoinStack size={102} style={styles.rewardsArt} />
            </View>
          </ScrollView>
          {displayedBalance === null && walletStatus === 'loading' && (
            <Text style={styles.balanceHint}>جارٍ تحديث الرصيد</Text>
          )}
          {walletStatus === 'error' && (
            <Pressable
              accessibilityRole="button"
              onPress={() => void refreshWallet()}
              style={styles.inlineRetry}>
              <Text style={styles.apiError}>تعذّر تحديث الرصيد</Text>
              <Text style={styles.retryLabel}>إعادة المحاولة</Text>
            </Pressable>
          )}
          <RewardsTaskList controller={controller} stacked={stacked} />
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="كيف يعمل الرصيد"
            onLayout={e => {
              ruleY.current = e.nativeEvent.layout.y;
            }}
            aria-expanded={rulesOpen}
            onPress={() => setWalletModal(rulesOpen ? null : 'rules')}
            style={({pressed}) => [
              styles.disclosure,
              styles.helpDisclosure,
              pressed && styles.pressed,
            ]}>
            <View style={styles.disclosureCopy}>
              <Text style={styles.rulesLinkLabel}>كيف يعمل الرصيد</Text>
            </View>
            <View
              style={{transform: [{rotate: rulesOpen ? '180deg' : '0deg'}]}}>
              <AccordionArrowDown width={18} height={18} />
            </View>
          </Pressable>
          {rulesOpen && (
            <View
              onLayout={() =>
                scroll.current?.scrollTo({
                  y: Math.max(0, ruleY.current - 8),
                  animated: false,
                })
              }
              style={{paddingTop: 8, paddingBottom: 14, gap: 7}}>
              {controller.displayedCoinRules.map((rule, i) => (
                <Text
                  key={i}
                  style={[
                    styles.rulesIntro,
                    {
                      color: '#bbc5d5',
                      fontSize: 14,
                      lineHeight: 24,
                      marginTop: 0,
                      marginBottom: 0,
                    },
                  ]}>
                  {formatArabicDisplayText(rule)}
                </Text>
              ))}
            </View>
          )}
        </ResponsiveFrame>
      </Content>
      {controller.walletModal === 'transactions' && (
        <RewardsDetailsSheet controller={controller} />
      )}
    </Container>
  );
};
export default WalletView;
