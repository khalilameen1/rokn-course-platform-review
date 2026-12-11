import {reminderTimeLabel} from '../../config/learningReminder';
import i18n from '../../localization/i18n.config';
import type {ComponentType} from 'react';
import type {SvgProps} from 'react-native-svg';
import {
  FullNameIcon,
  MoreBellIcon,
  MoreDeleteAccountIcon,
  MoreEditAccountIcon,
  MoreInfoIcon,
  MoreLogoutIcon,
  MoreRateAppIcon,
  SettingsClearHistoryIcon,
  SettingsDevicesIcon,
  SettingsFeedbackIcon,
  SettingsHistoryIcon,
  SettingsMarketingIcon,
  SettingsPortfolioIcon,
  SettingsPrivacyIcon,
  SettingsQualityIcon,
  SettingsReminderIcon,
  SettingsTermsIcon,
} from '../../assets/SVG';
import {toArabicDigits} from '../../constants/arabicFormatting';
import appConfig from '../../../app.json';
import {accountDeletionUrl} from '../../services/publicLinks';

export {accountDeletionUrl};

export const settingsAppVersion = toArabicDigits(appConfig.expo.version);

export const qualityLabel = (value: string) => {
  if (value === 'auto' || value === 'تلقائي') return 'تلقائي';
  if (value === 'data_saver' || value === 'توفير البيانات') {
    return 'توفير البيانات';
  }
  return toArabicDigits(value);
};

export {reminderTimeLabel};

export type SettingRowModel = {
  id: string;
  title: string;
  subtitle?: string;
  value?: string;
  onPress?: () => void;
  destructive?: boolean;
  toggle?: {value: boolean; onChange: (value: boolean) => void};
  isLast?: boolean;
  icon: ComponentType<SvgProps>;
};

export type SettingsSectionModel = {
  id: 'session' | 'account' | 'learning' | 'privacy' | 'about';
  title: string;
  rows: SettingRowModel[];
};

export type SettingsSectionsProps = {
  identityShown?: boolean;
  authenticated: boolean;
  canRateApp?: boolean;
  deletingAccount: boolean;
  marketingNotifications: boolean;
  notifications: boolean;
  quality: string;
  reminderHour: number;
  watchHistory: boolean;
  historyNotice?: string;
  onAbout: () => void;
  onClearWatchHistory: () => void;
  onDeleteAccount: () => void;
  onDevices: () => void;
  onEditAccount: () => void;
  onFeedback: () => void;
  onLogin: () => void;
  onLogout: () => void;
  onOpenQuality: () => void;
  onOpenReminderTime: () => void;
  onPortfolio: () => void;
  onPrivacyPolicy: () => void;
  onRateApp: () => void;
  onTermsOfUse: () => void;
  onToggleMarketing: (value: boolean) => void;
  onToggleNotifications: (value: boolean) => void;
  onToggleWatchHistory: (value: boolean) => void;
};

export const buildSettingsSections = (
  props: SettingsSectionsProps,
  t: (key: string) => string = i18n.t.bind(i18n),
): SettingsSectionModel[] => {
  const accountRows: SettingRowModel[] = props.authenticated
    ? [
        {
          id: 'account.edit',
          icon: MoreEditAccountIcon,
          onPress: props.onEditAccount,
          title: t('Account details'),
        },
        {
          id: 'account.portfolio',
          icon: SettingsPortfolioIcon,
          onPress: props.onPortfolio,
          title: 'ملف أعمالي',
        },
        {
          id: 'account.devices',
          icon: SettingsDevicesIcon,
          onPress: props.onDevices,
          title: 'الأجهزة المسجّلة',
        },
        {
          id: 'account.logout',
          icon: MoreLogoutIcon,
          onPress: props.onLogout,
          title: t('Sign out'),
        },
        {
          id: 'account.delete',
          destructive: true,
          icon: MoreDeleteAccountIcon,
          isLast: true,
          onPress: props.onDeleteAccount,
          title: props.deletingAccount
            ? t('Deleting account')
            : t('Delete account'),
        },
      ]
    : [
        {
          id: 'account.login',
          icon: FullNameIcon,
          isLast: true,
          onPress: props.onLogin,
          subtitle: t('Save your progress and saved items'),
          title: t('Sign in'),
        },
      ];

  const learningRows: SettingRowModel[] = [
    {
      id: 'learning.notifications',
      icon: MoreBellIcon,
      title: t('Device notifications'),
      subtitle: t('Controls all Rokn notifications on your device'),
      toggle: {
        value: props.notifications,
        onChange: props.onToggleNotifications,
      },
    },
    ...(props.notifications
      ? [
          {
            id: 'learning.reminder-time',
            icon: SettingsReminderIcon,
            onPress: props.onOpenReminderTime,
            title: t('Study reminder time'),
            value: reminderTimeLabel(props.reminderHour),
          } satisfies SettingRowModel,
        ]
      : []),
    {
      id: 'learning.quality',
      icon: SettingsQualityIcon,
      onPress: props.onOpenQuality,
      title: t('Video quality'),
      value: qualityLabel(props.quality),
    },
    {
      id: 'learning.history',
      icon: SettingsHistoryIcon,
      subtitle: t('Continue where you left off'),
      title: t('Watch history'),
      toggle: {value: props.watchHistory, onChange: props.onToggleWatchHistory},
    },
    {
      id: 'learning.clear-history',
      subtitle: props.historyNotice,
      destructive: true,
      icon: SettingsClearHistoryIcon,
      isLast: true,
      onPress: props.onClearWatchHistory,
      title: t('Clear watch history'),
    },
  ];

  const privacyRows: SettingRowModel[] = [
    ...(props.authenticated
      ? [
          {
            id: 'privacy.marketing',
            icon: SettingsMarketingIcon,
            title: t('Offers and news'),
            toggle: {
              value: props.marketingNotifications,
              onChange: props.onToggleMarketing,
            },
          } satisfies SettingRowModel,
        ]
      : []),
    {
      id: 'privacy.policy',
      icon: SettingsPrivacyIcon,
      onPress: props.onPrivacyPolicy,
      title: t('Privacy policy'),
    },
    {
      id: 'privacy.terms',
      icon: SettingsTermsIcon,
      isLast: !props.authenticated,
      onPress: props.onTermsOfUse,
      title: t('Terms of use'),
    },
    ...(props.authenticated
      ? [{
          id: 'privacy.support',
          icon: SettingsFeedbackIcon,
          isLast: true,
          onPress: props.onFeedback,
          title: t('Contact us'),
        }]
      : []),
  ];

  const aboutRows: SettingRowModel[] = [
    ...(props.canRateApp !== false
      ? [
          {
            id: 'about.rate',
            icon: MoreRateAppIcon,
            onPress: props.onRateApp,
            title: t('Rate Rokn'),
          } satisfies SettingRowModel,
        ]
      : []),
    {
      id: 'about.info',
      icon: MoreInfoIcon,
      isLast: true,
      onPress: props.onAbout,
      title: t('About Rokn'),
      value: settingsAppVersion,
    },
  ];

  return [
    {
      id: 'account',
      title: t('Account'),
      rows: accountRows.filter(
        r => !['account.logout', 'account.delete'].includes(r.id),
      ),
    },
    {id: 'learning', title: t('Learning and playback'), rows: learningRows},
    {id: 'privacy', title: t('Privacy and support'), rows: privacyRows},
    {id: 'about', title: t('About the app'), rows: aboutRows},
    ...(props.authenticated
      ? [
          {
            id: 'session' as const,
            title: 'إدارة الحساب',
            rows: accountRows.filter(r =>
              ['account.logout', 'account.delete'].includes(r.id),
            ),
          },
        ]
      : []),
  ];
};
