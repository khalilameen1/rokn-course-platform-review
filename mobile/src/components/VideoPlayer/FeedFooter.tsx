import React, {useState} from 'react';
import {
  Modal,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  type NativeSyntheticEvent,
  type TextLayoutEventData,
  useWindowDimensions,
  View,
} from 'react-native';
import {CloseChat} from '../../assets/SVG';
import {Palette, textDirection} from '../../constants/designSystem';
import {
  formatArabicNumber,
  formatAuthoredDisplayText,
} from '../../constants/arabicFormatting';
import {Fonts} from '../../constants/styleConstants';
import {CourseReel} from './types';

interface FeedFooterProps {
  data: CourseReel;
  bottomInset?: number;
  totalReels?: number;
}

const FeedFooter = ({data, totalReels, bottomInset = 0}: FeedFooterProps) => {
  const [expanded, setExpanded] = useState(false);
  const [canExpand, setCanExpand] = useState(false);
  const {height, fontScale} = useWindowDimensions();
  const compact = height < 620 || fontScale > 1.25;
  const caption = formatAuthoredDisplayText(data.caption ?? '');
  const captureCaptionLayout = (
    event: NativeSyntheticEvent<TextLayoutEventData>,
  ) => {
    setCanExpand(event.nativeEvent.lines.length > 2);
  };
  return (
    <View
      pointerEvents="box-none"
      style={[
        styles.container,
        compact && styles.containerCompact,
        {bottom: (compact ? 34 : 48) + bottomInset},
      ]}>
      <Text
        style={{
          color: 'rgba(255,255,255,.84)',
          fontFamily: Fonts.medium,
          fontSize: 12,
          textAlign: 'right',
          alignSelf: 'stretch',
        }}>
        {formatArabicNumber(data.reelNumber)}
        {totalReels ? ' من ' + formatArabicNumber(totalReels) : ''}
      </Text>
      <Text style={styles.title} numberOfLines={2}>
        {formatAuthoredDisplayText(data.title)}
      </Text>
      {!!data.caption && (
        <View style={styles.captionBlock}>
          <View
            accessible={false}
            accessibilityElementsHidden
            importantForAccessibility="no-hide-descendants"
            pointerEvents="none"
            style={styles.measure}>
            <Text style={styles.caption} onTextLayout={captureCaptionLayout}>
              {caption}
            </Text>
          </View>
          <Pressable
            accessibilityRole={canExpand ? 'button' : undefined}
            accessibilityLabel={canExpand ? 'عرض وصف الريل كاملًا' : undefined}
            disabled={!canExpand}
            hitSlop={{top: 10, bottom: 10, left: 4, right: 4}}
            onPress={() => setExpanded(true)}
            style={styles.captionBlock}>
            <Text style={styles.caption} numberOfLines={2}>
              {caption}
            </Text>
            {canExpand && (
              <Text style={styles.more} maxFontSizeMultiplier={1.15}>
                المزيد
              </Text>
            )}
          </Pressable>
          {expanded && (
            <Modal
              visible
              transparent
              statusBarTranslucent
              onRequestClose={() => setExpanded(false)}>
              <View style={styles.overlay}>
                <Pressable
                  style={StyleSheet.absoluteFill}
                  accessible={false}
                  onPress={() => setExpanded(false)}
                />
                <View style={styles.sheet} accessibilityViewIsModal>
                  <View style={styles.sheetHeader}>
                    <Text
                      accessibilityRole="header"
                      style={[styles.title, styles.sheetTitle]}>
                      وصف الريل
                    </Text>
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="إغلاق الوصف"
                      onPress={() => setExpanded(false)}
                      style={styles.close}>
                      <CloseChat width={18} height={18} />
                    </Pressable>
                  </View>
                  <ScrollView
                    style={styles.scroll}
                    contentContainerStyle={[
                      styles.sheetContent,
                      {paddingBottom: Math.max(24, bottomInset + 12)},
                    ]}>
                    <Text style={styles.caption}>{caption}</Text>
                  </ScrollView>
                </View>
              </View>
            </Modal>
          )}
        </View>
      )}
    </View>
  );
};

export default FeedFooter;

const styles = StyleSheet.create({
  container: {
    position: 'absolute',
    left: 16,
    right: 82,
    zIndex: 20,
    alignItems: 'flex-end',
    paddingHorizontal: 0,
    paddingVertical: 0,
    borderRadius: 14,
    backgroundColor: 'transparent',
  },
  containerCompact: {
    left: 12,
    right: 70,
  },
  numberPill: {
    minHeight: 25,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: 5,
  },
  numberText: {
    color: 'rgba(255,255,255,.82)',
    fontFamily: Fonts.medium,
    fontSize: 11,
  },
  title: {
    ...textDirection,
    alignSelf: 'stretch',
    color: '#FFFFFF',
    fontFamily: Fonts.bold,
    fontSize: 18,
    lineHeight: 27,
  },
  caption: {
    ...textDirection,
    alignSelf: 'stretch',
    marginTop: 4,
    color: 'rgba(255,255,255,.86)',
    fontFamily: Fonts.regular,
    fontSize: 13,
    lineHeight: 21,
  },
  more: {
    ...textDirection,
    alignSelf: 'stretch',
    color: '#FFFFFF',
    fontFamily: Fonts.semiBold,
    fontSize: 12,
    marginTop: 2,
  },
  measure: {position: 'absolute', top: 0, left: 0, right: 0, opacity: 0},
  overlay: {
    flex: 1,
    justifyContent: 'flex-end',
    backgroundColor: Palette.overlay,
  },
  sheet: {
    height: '72%',
    width: '100%',
    maxWidth: 620,
    alignSelf: 'center',
    backgroundColor: Palette.surface,
    borderTopLeftRadius: 18,
    borderTopRightRadius: 18,
  },
  sheetHeader: {
    flexDirection: 'row-reverse',
    alignItems: 'center',
    paddingHorizontal: 20,
    paddingTop: 10,
  },
  sheetTitle: {flex: 1, alignSelf: 'center'},
  close: {
    height: 44,
    width: 44,
    alignItems: 'center',
    justifyContent: 'center',
  },
  scroll: {flex: 1},
  sheetContent: {paddingHorizontal: 20},
  captionBlock: {
    alignSelf: 'stretch',
    minHeight: 24,
  },
});
