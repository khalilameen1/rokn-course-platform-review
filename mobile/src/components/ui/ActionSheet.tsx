import React from 'react';
import BottomSheet, {BottomSheetScrollView} from '@gorhom/bottom-sheet';
import {
  Modal,
  Pressable,
  StyleSheet,
  View,
  useWindowDimensions,
} from 'react-native';
import {GestureHandlerRootView} from 'react-native-gesture-handler';
import {Palette} from '../../constants/designSystem';
import {useReducedMotion} from '../../hooks/useReducedMotion';

type Props = {
  visible: boolean;
  onClose: () => void;
  onShow?: () => void;
  closeDisabled?: boolean;
  dismissOnBackdrop?: boolean;
  closeLabel?: string;
  heightPercent?: number;
  maxWidth?: number;
  children: React.ReactNode;
};

export function ActionSheet({
  visible,
  onClose,
  onShow,
  closeDisabled,
  dismissOnBackdrop = true,
  closeLabel = 'إغلاق',
  heightPercent,
  maxWidth = 620,
  children,
}: Props) {
  const {height} = useWindowDimensions();
  const reducedMotion = useReducedMotion();
  if (!visible) return null;
  const close = () => {
    if (!closeDisabled) onClose();
  };
  return (
    <Modal
      transparent
      visible
      statusBarTranslucent
      onRequestClose={close}
      onShow={onShow}
      animationType={reducedMotion ? 'none' : 'slide'}>
      <GestureHandlerRootView
        style={{flex: 1, backgroundColor: Palette.overlay}}>
        {dismissOnBackdrop && (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={closeLabel}
            disabled={closeDisabled}
            onPress={close}
            style={StyleSheet.absoluteFill}
          />
        )}
        <BottomSheet
          index={0}
          animateOnMount={false}
          handleComponent={null}
          keyboardBehavior="interactive"
          keyboardBlurBehavior="restore"
          android_keyboardInputMode="adjustResize"
          enableContentPanningGesture={false}
          enablePanDownToClose={false}
          enableDynamicSizing={heightPercent === undefined}
          maxDynamicContentSize={height * 0.92}
          snapPoints={
            heightPercent ? [(height * heightPercent) / 100] : undefined
          }
          containerStyle={{alignSelf: 'center', width: '100%', maxWidth}}
          backgroundStyle={{backgroundColor: Palette.surface}}>
          {heightPercent ? (
            <View accessibilityViewIsModal style={{flex: 1}}>
              {children}
            </View>
          ) : (
            <BottomSheetScrollView
              accessibilityViewIsModal
              keyboardShouldPersistTaps="handled"
              bounces={false}>
              {children}
            </BottomSheetScrollView>
          )}
        </BottomSheet>
      </GestureHandlerRootView>
    </Modal>
  );
}
