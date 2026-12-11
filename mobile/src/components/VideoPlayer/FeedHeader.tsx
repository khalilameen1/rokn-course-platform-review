import {RadioButton} from 'react-native-paper';
import ChevronRight from 'lucide-react-native/icons/chevron-right';
import EllipsisVertical from 'lucide-react-native/icons/ellipsis-vertical';
import {reelSpeeds} from '../../config/reelSpeeds';
import {useNavigation} from '@react-navigation/native';
import type {RootNavigation} from '../../navigation/types';
import React, {useCallback, useEffect, useState} from 'react';
import {
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  useWindowDimensions,
  View,
} from 'react-native';
import {
  formatArabicNumber,
  toArabicDigits,
} from '../../constants/arabicFormatting';
import {
  Palette,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {Fonts} from '../../constants/styleConstants';
import {VideoQuality} from './types';
import {goBackOrHome} from '../../navigation/rootNavigation';
import {useFocusedOverlayBack} from './useFocusedOverlayBack';

interface FeedHeaderProps {
  playbackSpeed: number;
  onPlaybackSpeedChange: (speed: number) => void;
  selectedQuality: VideoQuality;
  qualityOptions: VideoQuality[];
  onQualityChange: (quality: VideoQuality) => void;
  onOpenChange?: (open: boolean) => void;
  topInset?: number;
}

const qualityLabel = (quality: VideoQuality) =>
  quality === 'auto' ? 'تلقائي · موصى به' : toArabicDigits(quality);

const FeedHeader = ({
  playbackSpeed,
  onPlaybackSpeedChange,
  selectedQuality,
  qualityOptions,
  onQualityChange,
  onOpenChange,
  topInset = 0,
}: FeedHeaderProps) => {
  const navigation = useNavigation<RootNavigation>();
  const {height} = useWindowDimensions();
  const [open, setOpen] = useState(false);

  useEffect(() => {
    onOpenChange?.(open);
    return () => {
      if (open) onOpenChange?.(false);
    };
  }, [onOpenChange, open]);

  useEffect(() => {
    if (!qualityOptions.includes(selectedQuality)) {
      onQualityChange('auto');
    }
  }, [onQualityChange, qualityOptions, selectedQuality]);

  useFocusedOverlayBack(
    useCallback(() => {
      if (!open) return false;
      setOpen(false);
      return true;
    }, [open]),
  );

  return (
    <View pointerEvents="box-none" style={StyleSheet.absoluteFill}>
      <View style={[styles.header, {top: topInset + 8}]}>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="العودة"
          hitSlop={10}
          style={styles.iconButton}
          onPress={() => goBackOrHome(navigation)}>
          <ChevronRight size={22} color="#fff" strokeWidth={2.1} />
        </Pressable>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="إعدادات المشاهدة"
          hitSlop={10}
          style={styles.iconButton}
          onPress={() => setOpen(value => !value)}>
          <EllipsisVertical size={24} color="#fff" />
        </Pressable>
      </View>

      {open && (
        <>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إغلاق إعدادات المشاهدة"
            style={styles.backdrop}
            onPress={() => setOpen(false)}
          />
          <View
            accessibilityViewIsModal
            style={[
              styles.panel,
              {
                maxHeight: Math.max(180, height - topInset - 76),
                top: topInset + 58,
              },
            ]}>
            <ScrollView
              bounces={false}
              contentContainerStyle={styles.panelContent}
              showsVerticalScrollIndicator={false}>
              <Text accessibilityRole="header" style={styles.panelTitle}>
                إعدادات المشاهدة
              </Text>

              <Text style={styles.sectionLabel}>السرعة</Text>
              <RadioButton.Group
                value={String(playbackSpeed)}
                onValueChange={value => onPlaybackSpeedChange(Number(value))}>
                <View style={styles.choiceGrid}>
                  {reelSpeeds.map(speed => (
                    <RadioButton.Item
                      key={speed}
                      value={String(speed)}
                      label={
                        formatArabicNumber(speed, {
                          minimumFractionDigits: 1,
                          maximumFractionDigits: 2,
                        }) +
                        '×' +
                        (speed === 1 ? ' عادية' : '')
                      }
                      style={styles.choice}
                      labelStyle={styles.choiceLabel}
                      color={Palette.text}
                      uncheckedColor={Palette.textMuted}
                    />
                  ))}
                </View>
              </RadioButton.Group>

              <View style={styles.divider} />
              <Text style={styles.sectionLabel}>الجودة</Text>
              <RadioButton.Group
                value={selectedQuality}
                onValueChange={value => {
                  const quality = qualityOptions.find(
                    option => option === value,
                  );
                  if (quality) onQualityChange(quality);
                }}>
                <View style={styles.choiceGrid}>
                  {qualityOptions.map(quality => (
                    <RadioButton.Item
                      key={quality}
                      value={quality}
                      label={qualityLabel(quality)}
                      style={styles.choice}
                      labelStyle={styles.choiceLabel}
                      color={Palette.text}
                      uncheckedColor={Palette.textMuted}
                    />
                  ))}
                </View>
              </RadioButton.Group>
            </ScrollView>
          </View>
        </>
      )}
    </View>
  );
};

export default FeedHeader;

const styles = StyleSheet.create({
  header: {
    position: 'absolute',
    left: 12,
    right: 12,
    ...rtlRowStyle,
    justifyContent: 'space-between',
    zIndex: 70,
  },
  iconButton: {
    width: 48,
    height: 48,
    borderRadius: 16,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: 'transparent',
  },
  backdrop: {
    ...StyleSheet.absoluteFillObject,
    zIndex: 72,
    backgroundColor: 'rgba(0,0,0,.22)',
  },
  panel: {
    position: 'absolute',
    left: 12,
    right: 12,
    zIndex: 73,
    alignSelf: 'center',
    maxWidth: 430,
    padding: 18,
    borderRadius: 20,
    backgroundColor: Palette.surface,
    shadowColor: '#000',
    shadowOpacity: 0.35,
    shadowRadius: 22,
    shadowOffset: {width: 0, height: 12},
    elevation: 18,
  },
  panelContent: {
    flexGrow: 1,
  },
  panelTitle: {
    ...textDirection,
    color: '#FFFFFF',
    fontFamily: Fonts.bold,
    fontSize: 17,
    marginBottom: 17,
  },
  sectionLabel: {
    ...textDirection,
    color: Palette.textMuted,
    fontFamily: Fonts.medium,
    fontSize: 12,
    marginBottom: 10,
  },
  divider: {
    height: 1,
    backgroundColor: 'rgba(255,255,255,.1)',
    marginVertical: 17,
  },
  choiceGrid: {
    ...rtlRowStyle,
    flexWrap: 'wrap',
    gap: 8,
  },
  choice: {
    minHeight: 48,
    borderRadius: 12,
    paddingHorizontal: 8,
    backgroundColor: Palette.surfaceRaised,
  },
  choiceLabel: {
    ...textDirection,
    flexGrow: 0,
    flexShrink: 1,
    flexBasis: 'auto',
    fontFamily: Fonts.medium,
    fontSize: 13,
    color: Palette.text,
  },
});
