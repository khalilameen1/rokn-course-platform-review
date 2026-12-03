import {useTranslation} from 'react-i18next';
import i18n from '../../localization/i18n.config';
import {useNavigation, useRoute} from '@react-navigation/native';
import type {
  ProfileTab,
  RootNavigation,
  RootRoute,
} from '../../navigation/types';
import React, {useCallback, useEffect, useRef, useState} from 'react';
import Svg, {Path} from 'react-native-svg';
import {
  useWindowDimensions,
  Modal,
  Pressable,
  ScrollView,
  Text,
  View,
} from 'react-native';
import {RasterImage as Image} from '../../components/ui/RasterImage';
import {
  AddNewGroupIcon,
  SettingsIcon,
  ShareProfileIcon,
} from '../../assets/SVG';
import {
  Container,
  Content,
  TAB_SCREEN_EDGES,
} from '../../components/containers/Containers';
import {PremiumCard, ResponsiveFrame} from '../../components/ui/PremiumUI';
import HeaderWithBack from '../../components/view/HeaderWithBack';
import Certificates from './Certificates';
import Gallery from './Gallery';
import QRCode from '../../components/ui/QRCode';
import {QRIcon} from '../../components/ui/QRIcon';
import {DefaultAvatar} from '../../components/ui/DefaultAvatar';
import {profileStyles as styles} from './styles';
import {useProfileOverview} from './useProfileOverview';
import {openGuestLogin} from '../../navigation/journeyNavigation';
import {openRootTab} from '../../navigation/rootRoutes';

const tabs: {key: ProfileTab; label: string}[] = [
  {key: 'portfolio', label: 'My work'},
  {key: 'certificates', label: 'Certificates'},
];

export default function Profile() {
  const {t} = useTranslation(undefined, {i18n});
  const navigation = useNavigation<RootNavigation>();
  const route = useRoute<RootRoute<'Profile'>>();
  const [activeTab, setActiveTab] = useState<ProfileTab>('portfolio');
  const [failedAvatarUri, setFailedAvatarUri] = useState<string>();
  const dimensions = useWindowDimensions();
  const qrSize = Math.min(
    256,
    Math.max(115, Math.min(dimensions.width - 98, dimensions.height - 165)),
  );
  const [showPortfolioQr, setShowPortfolioQr] = useState(false);
  const {
    applyPortfolioProfile,
    authenticatedIdentity,
    avatarUri,
    canSharePortfolio,
    certificateHolderName,
    displayName,
    identityKey,
    profileError,
    portfolioSharingNotice,
    publicPortfolioUrl,
    refreshPortfolioShareUrl,
    retry,
    role,
    setHasShareablePortfolio,
    sharePortfolio,
  } = useProfileOverview();
  const showPortfolioActions = activeTab === 'portfolio' && canSharePortfolio;
  const qrContextRef = useRef({activeTab, identityKey, mounted: true});
  qrContextRef.current = {...qrContextRef.current, activeTab, identityKey};

  useEffect(() => {
    qrContextRef.current.mounted = true;
    return () => {
      qrContextRef.current.mounted = false;
    };
  }, []);

  useEffect(() => {
    if (!showPortfolioActions) setShowPortfolioQr(false);
  }, [showPortfolioActions]);

  useEffect(() => {
    const requestedTab = route.params?.tab;
    // A stale route from before المحفوظات moved to ركني may still carry
    // another tab; only the two أنا tabs are selectable. The أنا tab stays
    // mounted, so each navigation request (new params) applies its tab again.
    if (requestedTab === 'portfolio' || requestedTab === 'certificates') {
      setActiveTab(requestedTab);
    }
  }, [route.params]);

  // One-shot request from a passed project; consumed by the gallery.
  const clearAddPortfolioProject = useCallback(
    () => navigation.setParams({addPortfolioProjectId: undefined}),
    [navigation],
  );

  const renderHeader = (add?: () => void) => (
    <>
      <HeaderWithBack
        hasArrow={false}
        rightContent={() => (
          <Pressable
            accessibilityLabel="الإعدادات"
            accessibilityRole="button"
            onPress={() => navigation.navigate('Settings')}
            style={styles.headerButton}>
            <SettingsIcon />
          </Pressable>
        )}
        title="حسابي"
      />

      {!!profileError && authenticatedIdentity && (
        <Pressable
          accessibilityLiveRegion="polite"
          accessibilityRole="button"
          onPress={() => retry()}
          style={styles.staleNotice}>
          <Text style={styles.staleNoticeText}>{profileError}</Text>
          <Text style={styles.staleNoticeAction}>إعادة المحاولة</Text>
        </Pressable>
      )}

      <View style={styles.profileCard}>
        <View style={styles.profileTop}>
          <Pressable
            accessibilityHint="يفتح بيانات الحساب"
            accessibilityLabel={
              authenticatedIdentity
                ? `تغيير صورة ${displayName}`
                : 'تسجيل الدخول لتغيير صورة الحساب'
            }
            accessibilityRole="button"
            onPress={() =>
              authenticatedIdentity
                ? navigation.navigate('EditAccount')
                : openGuestLogin(navigation, {name: 'EditAccount'})
            }
            style={({pressed}) => [
              styles.avatarButton,
              pressed && styles.pressed,
            ]}>
            <View
              accessibilityElementsHidden
              importantForAccessibility="no-hide-descendants">
              {avatarUri && avatarUri !== failedAvatarUri ? (
                <Image
                  onError={() => setFailedAvatarUri(avatarUri)}
                  progressiveRenderingEnabled
                  resizeMethod="resize"
                  source={{uri: avatarUri}}
                  style={styles.avatar}
                />
              ) : (
                <DefaultAvatar
                  accessibilityLabel={`صورة ${displayName}`}
                  size={72}
                />
              )}
            </View>
          </Pressable>
          <View style={styles.profileCopy}>
            <Text style={styles.name}>{displayName}</Text>
            {!!role && <Text style={styles.role}>{role}</Text>}
          </View>
        </View>
      </View>

      <Modal
        animationType="fade"
        onRequestClose={() => setShowPortfolioQr(false)}
        statusBarTranslucent
        transparent
        visible={showPortfolioQr && showPortfolioActions}>
        <View style={styles.qrOverlay}>
          <View accessibilityViewIsModal style={{width: '100%', maxWidth: 348}}>
            <PremiumCard
              style={[
                styles.qrCard,
                {width: '100%', padding: 16, gap: 12, paddingBottom: 22},
              ]}>
              <View
                style={{
                  width: '100%',
                  flexDirection: 'row',
                  direction: 'rtl',
                  alignItems: 'center',
                  gap: 5,
                }}>
                <View style={{width: 40}} />
                <Text
                  accessibilityRole="header"
                  style={[
                    styles.qrTitle,
                    {
                      textAlign: 'center',
                      fontSize: 18,
                      lineHeight: 27,
                      flex: 1,
                    },
                  ]}>
                  أعمال {displayName}
                </Text>
                <Pressable
                  accessibilityLabel="إغلاق"
                  accessibilityRole="button"
                  hitSlop={4}
                  onPress={() => setShowPortfolioQr(false)}
                  style={{
                    width: 44,
                    minHeight: 44,
                    alignItems: 'center',
                    justifyContent: 'center',
                  }}>
                  <Svg width={19} height={19} viewBox="0 0 24 24">
                    <Path
                      d="m5 5 14 14M19 5 5 19"
                      fill="none"
                      stroke="#ced7e4"
                      strokeWidth={1.7}
                      strokeLinecap="round"
                    />
                  </Svg>
                </Pressable>
              </View>
              <QRCode
                accessibilityLabel="رمز QR لفتح البورتفوليو"
                size={qrSize}
                value={publicPortfolioUrl}
              />
            </PremiumCard>
          </View>
        </View>
      </Modal>

      <ScrollView
        accessibilityRole="tablist"
        contentContainerStyle={styles.tabs}
        horizontal
        showsHorizontalScrollIndicator={false}
        style={styles.tabBar}>
        {tabs.map(tab => {
          const selected = activeTab === tab.key;
          const label = t(tab.label);
          return (
            <Pressable
              accessibilityLabel={label}
              accessibilityRole="tab"
              aria-selected={selected}
              key={tab.key}
              onPress={() => setActiveTab(tab.key)}
              style={({pressed}) => [
                styles.tab,
                selected && styles.activeTab,
                pressed && styles.pressed,
              ]}>
              <Text
                numberOfLines={1}
                style={[styles.tabLabel, selected && styles.activeTabLabel]}>
                {label}
              </Text>
            </Pressable>
          );
        })}
      </ScrollView>
      {(add || showPortfolioActions) && (
        <View
          style={{
            flexDirection: 'row',
            direction: 'rtl',
            alignItems: 'center',
            justifyContent: 'space-between',
            marginBottom: 12,
          }}>
          {add && (
            <Pressable
              accessibilityLabel="إضافة مشروع"
              accessibilityRole="button"
              onPress={add}
              style={[
                styles.shareButton,
                {
                  direction: 'rtl',
                  flexDirection: 'row',
                  borderRadius: 10,
                },
              ]}>
              <AddNewGroupIcon width={22} height={22} />
              <Text style={styles.shareLabel}>إضافة مشروع</Text>
            </Pressable>
          )}
          {showPortfolioActions && (
            <View style={styles.publicActionButtons}>
              <Pressable
                accessibilityLabel="مشاركة البورتفوليو"
                accessibilityRole="button"
                onPress={() => void sharePortfolio()}
                style={({pressed}) => [
                  styles.qrButton,
                  {backgroundColor: 'transparent'},
                  pressed && styles.pressed,
                ]}>
                <ShareProfileIcon />
              </Pressable>
              <Pressable
                accessibilityLabel="عرض رمز QR للبورتفوليو"
                accessibilityRole="button"
                onPress={async () => {
                  const url = await refreshPortfolioShareUrl();
                  const current = qrContextRef.current;
                  if (
                    url &&
                    current.mounted &&
                    current.activeTab === 'portfolio' &&
                    current.identityKey === identityKey
                  ) {
                    setShowPortfolioQr(true);
                  }
                }}
                style={({pressed}) => [
                  styles.qrButton,
                  {backgroundColor: 'transparent'},
                  pressed && styles.pressed,
                ]}>
                <QRIcon />
              </Pressable>
            </View>
          )}
        </View>
      )}
    </>
  );

  return (
    <Container edges={TAB_SCREEN_EDGES} noPadding>
      {activeTab === 'portfolio' ? (
        <Gallery
          key={`portfolio:${identityKey}`}
          header={(add?: () => void) => (
            <>
              {renderHeader(add)}
              {!!portfolioSharingNotice && (
                <View
                  accessibilityLiveRegion="polite"
                  style={styles.staleNotice}>
                  <Text style={styles.staleNoticeText}>
                    {portfolioSharingNotice}
                  </Text>
                </View>
              )}
            </>
          )}
          identityKey={identityKey}
          onSubscriptions={hasSubscription =>
            openRootTab(navigation, hasSubscription ? 'MyCorner' : 'Home')
          }
          onSharePortfolio={canSharePortfolio ? sharePortfolio : undefined}
          onShareablePortfolioChange={setHasShareablePortfolio}
          portfolioPublicUrl={publicPortfolioUrl}
          onPortfolioProfileChange={applyPortfolioProfile}
          addFromProjectId={route.params?.addPortfolioProjectId}
          onAddFromProjectHandled={clearAddPortfolioProject}
        />
      ) : (
        <Content noPadding>
          <ResponsiveFrame>
            {renderHeader()}
            <Certificates
              key={`certificates:${identityKey}`}
              displayName={certificateHolderName}
            />
          </ResponsiveFrame>
        </Content>
      )}
    </Container>
  );
}
