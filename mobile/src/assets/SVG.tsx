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
export const ArrowRight = (props?: SvgProps) => (
  <Svg width={9} height={16} viewBox="0 0 9 16" fill="none" {...props}>
    <Path
      d="M8.94727 7.77832C8.94727 7.62598 8.9209 7.48535 8.86816 7.35645C8.80957 7.22754 8.72168 7.10449 8.60449 6.9873L1.75781 0.290039C1.55859 0.0966797 1.31836 0 1.03711 0C0.84375 0 0.670898 0.046875 0.518555 0.140625C0.360352 0.228516 0.234375 0.348633 0.140625 0.500977C0.046875 0.65332 0 0.826172 0 1.01953C0 1.29492 0.108398 1.54102 0.325195 1.75781L6.49512 7.77832L0.325195 13.7988C0.108398 14.0156 0 14.2646 0 14.5459C0 14.7334 0.046875 14.9033 0.140625 15.0557C0.234375 15.2139 0.360352 15.3369 0.518555 15.4248C0.670898 15.5186 0.84375 15.5654 1.03711 15.5654C1.31836 15.5654 1.55859 15.4658 1.75781 15.2666L8.60449 8.56934C8.72168 8.45215 8.80957 8.3291 8.86816 8.2002C8.9209 8.07129 8.94727 7.93066 8.94727 7.77832Z"
      fill="white"
    />
  </Svg>
);
export const SearchIcon = (props?: SvgProps) => (
  <Svg width={20} height={20} viewBox="0 0 20 20" fill="none" {...props}>
    <Circle
      cx={8.75}
      cy={8.75}
      r={5.75}
      stroke="currentColor"
      strokeWidth={1.7}
    />
    <Path
      d="M13 13L17 17"
      stroke="currentColor"
      strokeWidth={1.7}
      strokeLinecap="round"
    />
  </Svg>
);
export const CloseChat = (props?: SvgProps) => (
  <Svg width={14} height={14} viewBox="0 0 14 14" fill="none" {...props}>
    <Path
      fillRule="evenodd"
      clipRule="evenodd"
      d="M0.215232 0.215232C0.502209 -0.071744 0.967489 -0.071744 1.25446 0.215232L6.61364 5.5744L11.9728 0.215232C12.2598 -0.0717437 12.7251 -0.0717437 13.012 0.215232C13.299 0.502209 13.299 0.967489 13.012 1.25446L7.65287 6.61364L13.012 11.9728C13.299 12.2598 13.299 12.7251 13.012 13.012C12.7251 13.299 12.2598 13.299 11.9728 13.012L6.61364 7.65287L1.25446 13.012C0.967488 13.299 0.502208 13.299 0.215232 13.012C-0.071744 12.7251 -0.071744 12.2598 0.215232 11.9728L5.5744 6.61364L0.215232 1.25446C-0.0717437 0.967488 -0.0717437 0.502208 0.215232 0.215232Z"
      fill="white"
    />
  </Svg>
);
export const PasswordEye = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <G clipPath="url(#clip0_4418_9532)">
      <Path
        d="M15.58 11.9999C15.58 13.9799 13.98 15.5799 12 15.5799C10.02 15.5799 8.42004 13.9799 8.42004 11.9999C8.42004 10.0199 10.02 8.41992 12 8.41992C13.98 8.41992 15.58 10.0199 15.58 11.9999Z"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M12 20.2707C15.53 20.2707 18.82 18.1907 21.11 14.5907C22.01 13.1807 22.01 10.8107 21.11 9.4007C18.82 5.8007 15.53 3.7207 12 3.7207C8.46997 3.7207 5.17997 5.8007 2.88997 9.4007C1.98997 10.8107 1.98997 13.1807 2.88997 14.5907C5.17997 18.1907 8.46997 20.2707 12 20.2707Z"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_4418_9532">
        <Rect width={24} height={24} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);
export const PasswordEyeSlash = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <G clipPath="url(#clip0_4418_9538)">
      <Path
        d="M14.53 9.46992L9.47004 14.5299C8.82004 13.8799 8.42004 12.9899 8.42004 11.9999C8.42004 10.0199 10.02 8.41992 12 8.41992C12.99 8.41992 13.88 8.81992 14.53 9.46992Z"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M17.82 5.77047C16.07 4.45047 14.07 3.73047 12 3.73047C8.46997 3.73047 5.17997 5.81047 2.88997 9.41047C1.98997 10.8205 1.98997 13.1905 2.88997 14.6005C3.67997 15.8405 4.59997 16.9105 5.59997 17.7705"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M8.42004 19.5297C9.56004 20.0097 10.77 20.2697 12 20.2697C15.53 20.2697 18.82 18.1897 21.11 14.5897C22.01 13.1797 22.01 10.8097 21.11 9.39969C20.78 8.87969 20.42 8.38969 20.05 7.92969"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M15.5099 12.6992C15.2499 14.1092 14.0999 15.2592 12.6899 15.5192"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M9.47 14.5293L2 21.9993"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M22 2L14.53 9.47"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_4418_9538">
        <Rect width={24} height={24} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);
export const FullNameIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <G clipPath="url(#clip0_3111_32739)">
      <Path
        d="M12 12C14.7614 12 17 9.76142 17 7C17 4.23858 14.7614 2 12 2C9.23858 2 7 4.23858 7 7C7 9.76142 9.23858 12 12 12Z"
        stroke={props?.stroke || 'white'}
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M20.5901 22C20.5901 18.13 16.7402 15 12.0002 15C7.26015 15 3.41016 18.13 3.41016 22"
        stroke={props?.stroke || 'white'}
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_3111_32739">
        <Rect width={24} height={24} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);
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
    <Path d="M4 11v9h16v-9M3 7h18v4H3V7ZM12 7v13M12 7H8a2.5 2.5 0 1 1 2.5-2.5L12 7Zm0 0h4a2.5 2.5 0 1 0-2.5-2.5L12 7Z"
      stroke={props?.stroke || 'white'} strokeWidth={1.6} strokeLinecap="round" strokeLinejoin="round" />
  </Svg>
);

export const AccordionArrowDown = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M19.9201 8.9502L13.4001 15.4702C12.6301 16.2402 11.3701 16.2402 10.6001 15.4702L4.08008 8.9502"
      stroke="#fff"
      strokeWidth={1.5}
      strokeMiterlimit={10}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const AccordionArrowUp = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M19.9201 15.0496L13.4001 8.52965C12.6301 7.75965 11.3701 7.75965 10.6001 8.52965L4.08008 15.0496"
      stroke="#fff"
      strokeWidth={1.5}
      strokeMiterlimit={10}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const ShareProfileIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M8.68387 13.3419C8.88616 12.9381 9 12.4824 9 12C9 11.5176 8.88616 11.0619 8.68387 10.6581M8.68387 13.3419C8.19134 14.3251 7.17449 15 6 15C4.34315 15 3 13.6569 3 12C3 10.3431 4.34315 9 6 9C7.17449 9 8.19134 9.67492 8.68387 10.6581M8.68387 13.3419L15.3161 16.6581M8.68387 10.6581L15.3161 7.34193M15.3161 7.34193C15.8087 8.32508 16.8255 9 18 9C19.6569 9 21 7.65685 21 6C21 4.34315 19.6569 3 18 3C16.3431 3 15 4.34315 15 6C15 6.48237 15.1138 6.93815 15.3161 7.34193ZM15.3161 16.6581C15.1138 17.0619 15 17.5176 15 18C15 19.6569 16.3431 21 18 21C19.6569 21 21 19.6569 21 18C21 16.3431 19.6569 15 18 15C16.8255 15 15.8087 15.6749 15.3161 16.6581Z"
      stroke="white"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const NotificationIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <G clipPath="url(#clip0_655_7176)">
      <Path
        d="M20.8896 17.56V16.78C20.8896 16.22 20.5596 15.78 19.9996 15.45L19.2196 15.12C18.7796 15.01 18.4396 14.68 18.4396 14.23L17.7696 7.9C17.5496 6.34 16.5496 5.12 15.0996 4.46L13.6596 3.9C13.2196 3.68 12.8796 3.23 12.7696 2.79L12.5496 2.01H11.4396L11.2196 2.79C11.1096 3.23 10.7796 3.68 10.3296 3.9L8.88961 4.46C7.44961 5.13 6.44961 6.35 6.21961 7.9L5.54961 14.23C5.54961 14.67 5.21961 15.01 4.76961 15.12L3.98961 15.45C3.42961 15.78 3.09961 16.23 3.09961 16.78V17.56H20.8796H20.8896Z"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M7.55957 17.56C7.55957 20 9.55957 22 11.9996 22C14.4396 22 16.4396 20 16.4396 17.56"
        stroke="#fff"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_655_7176">
        <Rect width={24} height={24} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);
export const AddNewGroupIcon = (props?: SvgProps) => (
  <Svg width={33} height={33} viewBox="0 0 33 33" fill="none" {...props}>
    <Path
      d="M16.5 5.5V27.5M27.5 16.5L5.5 16.5"
      stroke="white"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const SettingsIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M10.3246 4.31731C10.751 2.5609 13.249 2.5609 13.6754 4.31731C13.9508 5.45193 15.2507 5.99038 16.2478 5.38285C17.7913 4.44239 19.5576 6.2087 18.6172 7.75218C18.0096 8.74925 18.5481 10.0492 19.6827 10.3246C21.4391 10.751 21.4391 13.249 19.6827 13.6754C18.5481 13.9508 18.0096 15.2507 18.6172 16.2478C19.5576 17.7913 17.7913 19.5576 16.2478 18.6172C15.2507 18.0096 13.9508 18.5481 13.6754 19.6827C13.249 21.4391 10.751 21.4391 10.3246 19.6827C10.0492 18.5481 8.74926 18.0096 7.75219 18.6172C6.2087 19.5576 4.44239 17.7913 5.38285 16.2478C5.99038 15.2507 5.45193 13.9508 4.31731 13.6754C2.5609 13.249 2.5609 10.751 4.31731 10.3246C5.45193 10.0492 5.99037 8.74926 5.38285 7.75218C4.44239 6.2087 6.2087 4.44239 7.75219 5.38285C8.74926 5.99037 10.0492 5.45193 10.3246 4.31731Z"
      stroke="white"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
    <Path
      d="M15 12C15 13.6569 13.6569 15 12 15C10.3431 15 9 13.6569 9 12C9 10.3431 10.3431 9 12 9C13.6569 9 15 10.3431 15 12Z"
      stroke="white"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const MoreSectionArrowLeft = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M14.9998 19.9201L8.47984 13.4001C7.70984 12.6301 7.70984 11.3701 8.47984 10.6001L14.9998 4.08008"
      stroke="#fff"
      strokeWidth={1.5}
      strokeMiterlimit={10}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const MoreBellIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M15 17H20L18.5951 15.5951C18.2141 15.2141 18 14.6973 18 14.1585V11C18 8.38757 16.3304 6.16509 14 5.34142V5C14 3.89543 13.1046 3 12 3C10.8954 3 10 3.89543 10 5V5.34142C7.66962 6.16509 6 8.38757 6 11V14.1585C6 14.6973 5.78595 15.2141 5.40493 15.5951L4 17H9M15 17V18C15 19.6569 13.6569 21 12 21C10.3431 21 9 19.6569 9 18V17M15 17H9"
      stroke="#47A3FF"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const MoreDeleteAccountIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M19 7L18.1327 19.1425C18.0579 20.1891 17.187 21 16.1378 21H7.86224C6.81296 21 5.94208 20.1891 5.86732 19.1425L5 7M10 11V17M14 11V17M15 7V4C15 3.44772 14.5523 3 14 3H10C9.44772 3 9 3.44772 9 4V7M4 7H20"
      stroke="#4194E9"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const MoreLogoutIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M8.8999 7.56023C9.2099 3.96023 11.0599 2.49023 15.1099 2.49023H15.2399C19.7099 2.49023 21.4999 4.28023 21.4999 8.75023V15.2702C21.4999 19.7402 19.7099 21.5302 15.2399 21.5302H15.1099C11.0899 21.5302 9.2399 20.0802 8.9099 16.5402"
      stroke="#4194E9"
      strokeWidth={1.5}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
    <Path
      d="M15.0001 12H3.62012"
      stroke="#4194E9"
      strokeWidth={1.5}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
    <Path
      d="M5.85 8.65039L2.5 12.0004L5.85 15.3504"
      stroke="#4194E9"
      strokeWidth={1.5}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);
export const MoreRateAppIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <G clipPath="url(#clip0_4418_9881)">
      <Path
        d="M17.29 4.14097L17.22 7.93095C17.21 8.45095 17.54 9.14097 17.96 9.45097L20.44 11.3309C22.03 12.5309 21.77 14.001 19.87 14.601L16.64 15.6109C16.1 15.7809 15.53 16.371 15.39 16.921L14.62 19.8609C14.01 22.1809 12.49 22.411 11.23 20.371L9.46999 17.5209C9.14999 17.0009 8.39 16.611 7.79 16.641L4.45003 16.811C2.06003 16.931 1.38002 15.551 2.94002 13.731L4.92 11.4309C5.29 11.0009 5.46 10.201 5.29 9.66096L4.28005 6.43095C3.69005 4.53095 4.75004 3.48096 6.64004 4.10096L9.59005 5.07096C10.09 5.23096 10.84 5.12095 11.26 4.81095L14.34 2.59095C16 1.39095 17.33 2.09097 17.29 4.14097Z"
        fill="#4194E9"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M21.91 22.0007L18.88 18.9707"
        fill="#4194E9"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_4418_9881">
        <Rect width={24} height={24} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);
export const MoreEditAccountIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <G clipPath="url(#clip0_3111_32739)">
      <Path
        d="M12 12C14.7614 12 17 9.76142 17 7C17 4.23858 14.7614 2 12 2C9.23858 2 7 4.23858 7 7C7 9.76142 9.23858 12 12 12Z"
        stroke="#4194E9"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Path
        d="M20.5901 22C20.5901 18.13 16.7402 15 12.0002 15C7.26015 15 3.41016 18.13 3.41016 22"
        stroke="#4194E9"
        strokeWidth={1.5}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </G>
    <Defs>
      <ClipPath id="clip0_3111_32739">
        <Rect width={24} height={24} fill="white" />
      </ClipPath>
    </Defs>
  </Svg>
);

export const MoreInfoIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path
      d="M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Z"
      stroke="#47A3FF"
      strokeWidth={1.8}
    />
    <Path d="M12 10v6" stroke="#47A3FF" strokeWidth={1.8} strokeLinecap="round" />
    <Path d="M12 7h.01" stroke="#47A3FF" strokeWidth={2.4} strokeLinecap="round" />
  </Svg>
);

const SETTINGS_ICON_COLOR = '#47A3FF';
const settingsIconProps = {
  stroke: SETTINGS_ICON_COLOR,
  strokeWidth: 1.8,
  strokeLinecap: 'round' as const,
  strokeLinejoin: 'round' as const,
};

export const SettingsPortfolioIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Rect x={3} y={5} width={18} height={15} rx={3} {...settingsIconProps} />
    <Path d="M9 5V3h6v2M3 11h18M10 14h4" {...settingsIconProps} />
  </Svg>
);

export const SettingsDevicesIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Rect x={3} y={3} width={11.5} height={18} rx={2.3} {...settingsIconProps} />
    <Path d="M7.5 6h2.5M8.7 18h.1" {...settingsIconProps} />
    <Rect x={16.5} y={7} width={4.5} height={12} rx={1.3} {...settingsIconProps} />
    <Path d="M18.7 16.5h.1" {...settingsIconProps} />
  </Svg>
);

export const SettingsReminderIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Circle cx={12} cy={13} r={8} {...settingsIconProps} />
    <Path d="M9 2h6M12 5v2M12 9v4l3 2" {...settingsIconProps} />
  </Svg>
);

export const SettingsQualityIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M4 6h8M16 6h4M4 12h3M11 12h9M4 18h10M18 18h2" {...settingsIconProps} />
    <Circle cx={14} cy={6} r={2} {...settingsIconProps} />
    <Circle cx={9} cy={12} r={2} {...settingsIconProps} />
    <Circle cx={16} cy={18} r={2} {...settingsIconProps} />
  </Svg>
);

export const SettingsHistoryIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M4.6 7.4A8.5 8.5 0 1 1 3.5 14M3 5v4h4" {...settingsIconProps} />
    <Path d="M12 8v4l2.7 1.7" {...settingsIconProps} />
  </Svg>
);

export const SettingsClearHistoryIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M4.6 7.4A8.5 8.5 0 0 1 18 5.8M3 5v4h4M5.6 17.4A8.5 8.5 0 0 0 18 18" {...settingsIconProps} />
    <Path d="m15.5 10 5 5M20.5 10l-5 5" {...settingsIconProps} />
  </Svg>
);

export const SettingsMarketingIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M4 10v4h4l8 4V6l-8 4H4ZM16 9c2 .8 3 1.8 3 3s-1 2.2-3 3M7 14l1.5 5h3" {...settingsIconProps} />
  </Svg>
);

export const SettingsPrivacyIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M12 3 20 6v5c0 5-3.4 8.3-8 10-4.6-1.7-8-5-8-10V6l8-3Z" {...settingsIconProps} />
    <Path d="m8.5 12 2.2 2.2 4.8-5" {...settingsIconProps} />
  </Svg>
);

export const SettingsTermsIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M6 3h9l4 4v14H6V3Z" {...settingsIconProps} />
    <Path d="M15 3v5h4M9 12h7M9 16h7" {...settingsIconProps} />
  </Svg>
);

export const SettingsFeedbackIcon = (props?: SvgProps) => (
  <Svg width={24} height={24} viewBox="0 0 24 24" fill="none" {...props}>
    <Path d="M4 4h16v13H9l-5 4V4Z" {...settingsIconProps} />
    <Path d="M12 8v4M12 14.5h.01" {...settingsIconProps} />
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
