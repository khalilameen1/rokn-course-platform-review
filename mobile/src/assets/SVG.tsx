import React from 'react';
import Svg, {
  Rect,
  Path,
  SvgProps,
  G,
  Defs,
  ClipPath,
  Circle,
} from 'react-native-svg';
import AlarmClock from 'lucide-react-native/icons/alarm-clock';
import Bell from 'lucide-react-native/icons/bell';
import BriefcaseBusiness from 'lucide-react-native/icons/briefcase-business';
import ChevronDown from 'lucide-react-native/icons/chevron-down';
import ChevronLeft from 'lucide-react-native/icons/chevron-left';
import ChevronRight from 'lucide-react-native/icons/chevron-right';
import ChevronUp from 'lucide-react-native/icons/chevron-up';
import Eye from 'lucide-react-native/icons/eye';
import EyeOff from 'lucide-react-native/icons/eye-off';
import FileText from 'lucide-react-native/icons/file-text';
import History from 'lucide-react-native/icons/history';
import Info from 'lucide-react-native/icons/info';
import ListX from 'lucide-react-native/icons/list-x';
import LogOut from 'lucide-react-native/icons/log-out';
import Megaphone from 'lucide-react-native/icons/megaphone';
import MessageSquare from 'lucide-react-native/icons/message-square';
import MonitorSmartphone from 'lucide-react-native/icons/monitor-smartphone';
import Plus from 'lucide-react-native/icons/plus';
import Search from 'lucide-react-native/icons/search';
import Settings from 'lucide-react-native/icons/settings';
import Share2 from 'lucide-react-native/icons/share-2';
import Shield from 'lucide-react-native/icons/shield';
import SlidersHorizontal from 'lucide-react-native/icons/sliders-horizontal';
import Star from 'lucide-react-native/icons/star';
import Trash2 from 'lucide-react-native/icons/trash-2';
import UserRound from 'lucide-react-native/icons/user-round';
import UserRoundPen from 'lucide-react-native/icons/user-round-pen';
import X from 'lucide-react-native/icons/x';

function icon(
  Glyph: typeof Bell,
  width = 24,
  height = 24,
  color = 'white',
  strokeWidth = 2,
) {
  return function Icon(props: SvgProps) {
    return (
      <Glyph
        width={width}
        height={height}
        color={color}
        strokeWidth={strokeWidth}
        {...props}
      />
    );
  };
}

export const ArrowRight = icon(ChevronRight, 9, 16);
export const SearchIcon = icon(Search, 20, 20, 'currentColor', 1.7);
export const CloseChat = icon(X, 14, 14);
export const PasswordEye = icon(Eye, 24, 24, 'white', 1.5);
export const PasswordEyeSlash = icon(EyeOff, 24, 24, 'white', 1.5);
export const FullNameIcon = icon(UserRound, 24, 24, 'white', 1.5);
export const AccordionArrowDown = icon(ChevronDown, 24, 24, 'white', 1.5);
export const AccordionArrowUp = icon(ChevronUp, 24, 24, 'white', 1.5);
export const ShareProfileIcon = icon(Share2);
export const NotificationIcon = icon(Bell, 24, 24, 'white', 1.5);
export const AddNewGroupIcon = icon(Plus, 33, 33);
export const SettingsIcon = icon(Settings);
export const MoreSectionArrowLeft = icon(ChevronLeft, 24, 24, 'white', 1.5);
export const MoreBellIcon = icon(Bell, 24, 24, '#47A3FF');
export const MoreDeleteAccountIcon = icon(Trash2, 24, 24, '#4194E9');
export const MoreLogoutIcon = icon(LogOut, 24, 24, '#4194E9', 1.5);
export const MoreRateAppIcon = icon(Star, 24, 24, '#4194E9', 1.5);
export const MoreEditAccountIcon = icon(UserRoundPen, 24, 24, '#4194E9', 1.5);
export const MoreInfoIcon = icon(Info, 24, 24, '#47A3FF', 1.8);
export const SettingsPortfolioIcon = icon(
  BriefcaseBusiness,
  24,
  24,
  '#47A3FF',
  1.8,
);
export const SettingsDevicesIcon = icon(
  MonitorSmartphone,
  24,
  24,
  '#47A3FF',
  1.8,
);
export const SettingsReminderIcon = icon(AlarmClock, 24, 24, '#47A3FF', 1.8);
export const SettingsQualityIcon = icon(
  SlidersHorizontal,
  24,
  24,
  '#47A3FF',
  1.8,
);
export const SettingsHistoryIcon = icon(History, 24, 24, '#47A3FF', 1.8);
export const SettingsClearHistoryIcon = icon(ListX, 24, 24, '#47A3FF', 1.8);
export const SettingsMarketingIcon = icon(Megaphone, 24, 24, '#47A3FF', 1.8);
export const SettingsPrivacyIcon = icon(Shield, 24, 24, '#47A3FF', 1.8);
export const SettingsTermsIcon = icon(FileText, 24, 24, '#47A3FF', 1.8);
export const SettingsFeedbackIcon = icon(MessageSquare, 24, 24, '#47A3FF', 1.8);

export const HomeIcon = (props?: SvgProps) => (
  <Svg width={23} height={23} viewBox="0 0 23 23" fill="none" {...props}>
    <Path
      d="M1 11.5L3.33333 9.16667M3.33333 9.16667L11.5 1L19.6667 9.16667M3.33333 9.16667V20.8333C3.33333 21.4777 3.85567 22 4.5 22H8M19.6667 9.16667L22 11.5M19.6667 9.16667V20.8333C19.6667 21.4777 19.1443 22 18.5 22H15M8 22C8.64433 22 9.16667 21.4777 9.16667 20.8333V16.1667C9.16667 15.5223 9.689 15 10.3333 15H12.6667C13.311 15 13.8333 15.5223 13.8333 16.1667V20.8333C13.8333 21.4777 14.3557 22 15 22M8 22H15"
      stroke={props?.stroke || 'white'}
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const MyCornerIcon = (props?: SvgProps) => (
  <Svg width={25} height={21} viewBox="0 0 25 21" fill="none" {...props}>
    <Path
      d="M2.08168 9.13283C1.39145 9.13283 0.871953 8.95846 0.523203 8.60971C0.174453 8.25369 7.8354e-05 7.71604 7.8354e-05 6.99674V2.12514C7.8354e-05 1.40584 0.174453 0.871817 0.523203 0.523067C0.871953 0.174317 1.39145 -5.83492e-05 2.08168 -5.83492e-05H9.13297C9.8232 -5.83492e-05 10.3427 0.174317 10.6914 0.523067C11.0402 0.871817 11.2146 1.40584 11.2146 2.12514V6.99674C11.2146 7.71604 11.0402 8.25369 10.6914 8.60971C10.3427 8.95846 9.8232 9.13283 9.13297 9.13283H2.08168ZM2.10348 7.59615H9.10027C9.28918 7.59615 9.43086 7.54529 9.52531 7.44357C9.62703 7.34186 9.67789 7.19291 9.67789 6.99674V2.12514C9.67789 1.92897 9.62703 1.78365 9.52531 1.6892C9.43086 1.58748 9.28918 1.53662 9.10027 1.53662H2.10348C1.91457 1.53662 1.77289 1.58748 1.67844 1.6892C1.58398 1.78365 1.53676 1.92897 1.53676 2.12514V6.99674C1.53676 7.19291 1.58398 7.34186 1.67844 7.44357C1.77289 7.54529 1.91457 7.59615 2.10348 7.59615ZM15.1053 9.13283C14.4151 9.13283 13.8956 8.95846 13.5468 8.60971C13.1981 8.25369 13.0237 7.71604 13.0237 6.99674V2.12514C13.0237 1.40584 13.1981 0.871817 13.5468 0.523067C13.8956 0.174317 14.4151 -5.83492e-05 15.1053 -5.83492e-05H22.1566C22.8468 -5.83492e-05 23.3663 0.174317 23.7151 0.523067C24.0638 0.871817 24.2382 1.40584 24.2382 2.12514V6.99674C24.2382 7.71604 24.0638 8.25369 23.7151 8.60971C23.3663 8.95846 22.8468 9.13283 22.1566 9.13283H15.1053ZM15.138 7.59615H22.1348C22.3237 7.59615 22.4654 7.54529 22.5598 7.44357C22.6543 7.34186 22.7015 7.19291 22.7015 6.99674V2.12514C22.7015 1.92897 22.6543 1.78365 22.5598 1.6892C22.4654 1.58748 22.3237 1.53662 22.1348 1.53662H15.138C14.9418 1.53662 14.7965 1.58748 14.7021 1.6892C14.6076 1.78365 14.5604 1.92897 14.5604 2.12514V6.99674C14.5604 7.19291 14.6076 7.34186 14.7021 7.44357C14.7965 7.54529 14.9418 7.59615 15.138 7.59615ZM2.08168 20.064C1.39145 20.064 0.871953 19.8896 0.523203 19.5408C0.174453 19.1921 7.8354e-05 18.6581 7.8354e-05 17.9388V13.0563C7.8354e-05 12.3442 0.174453 11.8138 0.523203 11.4651C0.871953 11.1091 1.39145 10.9311 2.08168 10.9311H9.13297C9.8232 10.9311 10.3427 11.1091 10.6914 11.4651C11.0402 11.8138 11.2146 12.3442 11.2146 13.0563V17.9388C11.2146 18.6581 11.0402 19.1921 10.6914 19.5408C10.3427 19.8896 9.8232 20.064 9.13297 20.064H2.08168ZM2.10348 18.5273H9.10027C9.28918 18.5273 9.43086 18.4764 9.52531 18.3747C9.62703 18.2803 9.67789 18.1349 9.67789 17.9388V13.0672C9.67789 12.8637 9.62703 12.7148 9.52531 12.6203C9.43086 12.5186 9.28918 12.4678 9.10027 12.4678H2.10348C1.91457 12.4678 1.77289 12.5186 1.67844 12.6203C1.58398 12.7148 1.53676 12.8637 1.53676 13.0672V17.9388C1.53676 18.1349 1.58398 18.2803 1.67844 18.3747C1.77289 18.4764 1.91457 18.5273 2.10348 18.5273ZM15.1053 20.064C14.4151 20.064 13.8956 19.8896 13.5468 19.5408C13.1981 19.1921 13.0237 18.6581 13.0237 17.9388V13.0563C13.0237 12.3442 13.1981 11.8138 13.5468 11.4651C13.8956 11.1091 14.4151 10.9311 15.1053 10.9311H22.1566C22.8468 10.9311 23.3663 11.1091 23.7151 11.4651C24.0638 11.8138 24.2382 12.3442 24.2382 13.0563V17.9388C24.2382 18.6581 24.0638 19.1921 23.7151 19.5408C23.3663 19.8896 22.8468 20.064 22.1566 20.064H15.1053ZM15.138 18.5273H22.1348C22.3237 18.5273 22.4654 18.4764 22.5598 18.3747C22.6543 18.2803 22.7015 18.1349 22.7015 17.9388V13.0672C22.7015 12.8637 22.6543 12.7148 22.5598 12.6203C22.4654 12.5186 22.3237 12.4678 22.1348 12.4678H15.138C14.9418 12.4678 14.7965 12.5186 14.7021 12.6203C14.6076 12.7148 14.5604 12.8637 14.5604 13.0672V17.9388C14.5604 18.1349 14.6076 18.2803 14.7021 18.3747C14.7965 18.4764 14.9418 18.5273 15.138 18.5273Z"
      fill={props?.fill || 'white'}
      fillOpacity={0.6}
    />
  </Svg>
);
export const RewardsIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M4 11v9h16v-9M3 7h18v4H3V7ZM12 7v13M12 7H8a2.5 2.5 0 1 1 2.5-2.5L12 7Zm0 0h4a2.5 2.5 0 1 0-2.5-2.5L12 7Z"
      stroke={props?.stroke || 'white'}
      strokeWidth={1.6}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);

export const PlayInSavedVideosIcon = (props?: SvgProps) => (
  <Svg width={23} height={23} viewBox="0 0 23 23" fill="none" {...props}>
    <G clipPath="url(#clip0_409_642)">
      <Circle opacity={0.85} cx={11.5} cy={11.5} r={11.5} fill="#F0EEFF" />
      <Path
        d="M15.543 12.2703C15.5093 12.3122 15.3521 12.4904 15.2285 12.6056L15.1611 12.6685C14.2178 13.6222 11.8706 15.0579 10.6802 15.5191C10.6802 15.5295 9.97266 15.802 9.63574 15.8125H9.59082C9.07422 15.8125 8.59131 15.54 8.34424 15.0999C8.20947 14.8588 8.08594 14.1567 8.07471 14.1462C7.97363 13.5174 7.90625 12.5543 7.90625 11.4948C7.90625 10.3839 7.97363 9.37781 8.09717 8.75949C8.09717 8.74901 8.2207 8.1831 8.29932 7.99446C8.42285 7.72198 8.64746 7.49142 8.92822 7.3447C9.15283 7.2399 9.38867 7.1875 9.63574 7.1875C9.89404 7.19798 10.377 7.35623 10.5679 7.42854C11.8257 7.88966 14.229 9.39877 15.1499 10.321C15.3071 10.4677 15.4756 10.6459 15.5205 10.6878C15.7114 10.9184 15.8125 11.2013 15.8125 11.5063C15.8125 11.7777 15.7227 12.0502 15.543 12.2703Z"
        fill="#1B163F"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_409_642">
        <Rect width={23} height={23} rx={11.5} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);
