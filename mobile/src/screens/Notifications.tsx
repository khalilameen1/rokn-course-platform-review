import {useNavigation} from '@react-navigation/native';
import React, {useCallback, useMemo} from 'react';
import {
  FlatList,
  type ListRenderItemInfo,
  Platform,
  Pressable,
  Text,
  View,
} from 'react-native';
import {RasterImage as Image} from '../components/ui/RasterImage';
import {NotificationIcon} from '../assets/SVG';
import {Container} from '../components/containers/Containers';
import {StatusView} from '../components/ui/PremiumUI';
import {RoknCoinStack} from '../components/ui/RoknCoin';
import HeaderWithBack from '../components/view/HeaderWithBack';
import {
  formatArabicDisplayText,
  formatAuthoredDisplayText,
} from '../constants/arabicFormatting';
import Svg, {Path} from 'react-native-svg';
import {Palette, Type, useResponsiveLayout} from '../constants/designSystem';
import {openGuestLogin} from '../navigation/journeyNavigation';
import type {RootNavigation} from '../navigation/types';
import {
  notificationImageKey,
  type NotificationItem,
} from './notifications/model';
import {notificationStyles as styles} from './notifications/styles';
import {useNotificationsInbox} from './notifications/useNotificationsInbox';

export default function Notifications() {
  const navigation = useNavigation<RootNavigation>();
  const {width, fontScale, contentWidth, gutter} = useResponsiveLayout();
  const compactLayout = width < 380 || fontScale > 1.2;
  const {
    failedImages,
    hasMoreNotifications,
    hasUnread,
    loadMoreNotifications,
    loading,
    loadingMore,
    markAllRead,
    markImageFailed,
    notificationError,
    openNotification,
    refreshNotifications,
    screenReaderEnabled,
    serverSession,
    source,
  } = useNotificationsInbox();

  const renderNotification = useCallback(
    ({item}: ListRenderItemInfo<NotificationItem>) => {
      const read = item.read;
      const actionable = Boolean(item.link) || !read;
      const imageKey = notificationImageKey(item.image);
      const imageFailed = failedImages[item.id] === imageKey;
      return (
        <View
          style={[
            styles.itemFrame,
            {maxWidth: contentWidth, paddingHorizontal: gutter},
          ]}>
          <Pressable
            accessibilityHint={
              item.link ? item.actionLabel || 'يفتح الإشعار' : undefined
            }
            accessibilityLabel={[
              item.title,
              item.description,
              item.time,
              !read ? 'غير مقروء' : '',
            ]
              .filter(Boolean)
              .join('\n')}
            accessibilityRole={
              item.link ? 'link' : actionable ? 'button' : undefined
            }
            disabled={!actionable}
            onPress={() => openNotification(item, read)}
            style={({pressed}) => [
              styles.row,
              compactLayout && styles.rowCompact,

              pressed && styles.pressed,
            ]}>
            <View
              style={[
                styles.mark,
                item.tone === 'coins' && styles.coinMark,
                item.tone === 'project' && styles.projectMark,
                compactLayout && styles.markCompact,
                Boolean(item.image) && !imageFailed && styles.courseMark,
              ]}>
              {item.tone === 'coins' ? (
                <RoknCoinStack size={compactLayout ? 34 : 42} />
              ) : item.image && !imageFailed ? (
                <Image
                  accessibilityElementsHidden
                  fadeDuration={120}
                  importantForAccessibility="no"
                  onError={() => markImageFailed(item.id, imageKey)}
                  progressiveRenderingEnabled
                  resizeMethod="resize"
                  source={item.image}
                  style={styles.courseImage}
                />
              ) : (
                <NotificationIcon width={23} height={23} />
              )}
            </View>
            <View style={styles.copy}>
              <View style={[styles.titleRow, {gap: 6}]}>
                {!read && (
                  <View
                    testID="inbox-unread"
                    style={{
                      width: 7,
                      height: 7,
                      borderRadius: 4,
                      backgroundColor: Palette.primary,
                      flexShrink: 0,
                    }}
                  />
                )}
                <Text
                  numberOfLines={item.link ? 2 : undefined}
                  style={[styles.title, read && {color: Palette.textMuted}]}>
                  {formatAuthoredDisplayText(item.title)}
                </Text>
              </View>
              {!!item.description && (
                <Text
                  numberOfLines={
                    item.link ? (compactLayout ? 4 : 3) : undefined
                  }
                  style={styles.description}>
                  {formatAuthoredDisplayText(item.description)}
                </Text>
              )}
              {!!item.time && (
                <Text style={styles.time}>
                  {formatArabicDisplayText(item.time)}
                </Text>
              )}
            </View>
            {!!item.link && (
              <View testID="inbox-open" style={{alignSelf: 'center'}}>
                <Svg width={18} height={18} viewBox="0 0 24 24">
                  <Path
                    d="m15 6-6 6 6 6"
                    stroke={Palette.textMuted}
                    strokeWidth={1.7}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    fill="none"
                  />
                </Svg>
              </View>
            )}
          </Pressable>
        </View>
      );
    },
    [
      compactLayout,
      contentWidth,
      failedImages,
      gutter,
      markImageFailed,
      openNotification,
    ],
  );

  const frameStyle = useMemo(
    () => ({maxWidth: contentWidth, paddingHorizontal: gutter}),
    [contentWidth, gutter],
  );
  const showLoading = loading && !source.length;
  const showError =
    !showLoading &&
    notificationError &&
    serverSession !== false &&
    !source.length;
  const guestNeedsAccount = serverSession === false;

  const markAction = (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel="تحديد الكل كمقروء"
      onPress={markAllRead}
      style={{
        minHeight: 48,
        justifyContent: 'center',
        alignSelf: 'flex-start',
        paddingHorizontal: 6,
      }}>
      <Text style={{...Type.caption, color: Palette.primaryText}}>
        تحديد الكل كمقروء
      </Text>
    </Pressable>
  );
  return (
    <Container noPadding>
      <FlatList
        accessibilityRole="list"
        contentContainerStyle={styles.listContent}
        data={source}
        initialNumToRender={8}
        keyExtractor={item => item.id}
        ListHeaderComponent={
          <View style={[styles.headerFrame, frameStyle]}>
            <HeaderWithBack
              title="الإشعارات"
              styleTitle={{textAlign: 'right'}}
              leftContent={
                source.length > 0 && hasUnread && fontScale <= 1.2
                  ? () => markAction
                  : undefined
              }
            />
            {fontScale > 1.2 && hasUnread && source.length > 0 && markAction}
            {showLoading ? (
              <StatusView
                state="loading"
                description="جارٍ التحديث"
                title="الإشعارات"
              />
            ) : showError ? (
              <StatusView
                actionLabel="إعادة المحاولة"
                description={notificationError}
                onAction={refreshNotifications}
                state="error"
                title="تعذّر تحديث الإشعارات"
              />
            ) : guestNeedsAccount ? (
              <StatusView
                actionLabel="تسجيل الدخول"
                description="سجّل الدخول لعرض تحديثات كورساتك ومكافآتك"
                onAction={() =>
                  openGuestLogin(navigation, {name: 'Notifications'})
                }
                state="empty"
                title="إشعاراتك مرتبطة بحسابك"
              />
            ) : !source.length ? (
              <Text style={styles.emptyTitle}>لا توجد إشعارات</Text>
            ) : notificationError && serverSession === true ? (
              <Pressable
                accessibilityLiveRegion="polite"
                accessibilityRole="button"
                onPress={refreshNotifications}
                style={styles.staleNotice}>
                <Text style={styles.staleNoticeText}>{notificationError}</Text>
                <Text style={styles.staleNoticeAction}>إعادة المحاولة</Text>
              </Pressable>
            ) : null}
          </View>
        }
        ListFooterComponent={
          serverSession === true && hasMoreNotifications ? (
            <View style={[styles.footerFrame, frameStyle]}>
              <Pressable
                accessibilityRole="button"
                accessibilityState={{busy: loadingMore, disabled: loadingMore}}
                disabled={loadingMore}
                onPress={() => void loadMoreNotifications()}
                style={({pressed}) => [
                  styles.loadMore,
                  pressed && styles.pressed,
                  loadingMore && styles.loadMoreDisabled,
                ]}>
                <Text style={styles.loadMoreText}>
                  {loadingMore ? 'نحمّل الأقدم' : 'عرض إشعارات أقدم'}
                </Text>
              </Pressable>
            </View>
          ) : null
        }
        maxToRenderPerBatch={8}
        onRefresh={() => void refreshNotifications()}
        refreshing={loading && source.length > 0}
        removeClippedSubviews={
          Platform.OS === 'android' && !screenReaderEnabled
        }
        renderItem={renderNotification}
        showsVerticalScrollIndicator={false}
        updateCellsBatchingPeriod={40}
        windowSize={7}
      />
    </Container>
  );
}
