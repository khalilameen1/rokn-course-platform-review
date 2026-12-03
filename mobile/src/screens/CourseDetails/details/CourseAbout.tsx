import React, {useState} from 'react';
import {Pressable, Text, View} from 'react-native';
import {RasterImage as Image} from '../../../components/ui/RasterImage';
import {AccordionArrowDown, AccordionArrowUp} from '../../../assets/SVG';
import {formatAuthoredDisplayText} from '../../../constants/arabicFormatting';
import type {CourseDetails} from '../../../services/roknApi';
import styles from './styles';

const CourseDescription = ({text}: {text: string}) => {
  const [expanded, setExpanded] = useState(false);
  const [overflows, setOverflows] = useState(false);
  const displayText = formatAuthoredDisplayText(text);
  return (
    <View style={styles.description}>
      {/* Measure at the actual width and OS font size, not a character count.
          The measuring copy is never exposed visually or to screen readers. */}
      <View
        accessible={false}
        accessibilityElementsHidden
        importantForAccessibility="no-hide-descendants"
        pointerEvents="none"
        style={styles.descriptionMeasure}>
        <Text
          style={styles.bodyCopy}
          onTextLayout={event =>
            setOverflows(event.nativeEvent.lines.length > 4)
          }>
          {displayText}
        </Text>
      </View>
      <Text style={styles.bodyCopy} numberOfLines={expanded ? undefined : 4}>
        {displayText}
      </Text>
      {overflows && (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={
            expanded ? 'عرض أقل من وصف الكورس' : 'عرض وصف الكورس كاملًا'
          }
          accessibilityState={{expanded}}
          style={styles.descriptionToggle}
          onPress={() => setExpanded(value => !value)}>
          <Text style={styles.descriptionToggleText}>
            {expanded ? 'عرض أقل' : 'عرض المزيد'}
          </Text>
          {expanded ? (
            <AccordionArrowUp accessible={false} />
          ) : (
            <AccordionArrowDown accessible={false} />
          )}
        </Pressable>
      )}
    </View>
  );
};

export const InstructorByline = ({details}: {details: CourseDetails}) => {
  const [expanded, setExpanded] = useState(false);
  const name = formatAuthoredDisplayText(details.instructor?.trim() || '');
  if (!name) return null;
  const bio = details.instructorBio?.trim();
  const label = 'مع ' + name;
  const content = (
    <>
      {!!details.instructorImage?.trim() && (
        <Image
          source={{uri: details.instructorImage}}
          style={{width: 28, height: 28, borderRadius: 14}}
        />
      )}
      <Text style={[styles.instructorByline, {marginTop: 0, flexShrink: 1}]}>
        {label}
      </Text>
      {!!bio && (
        <View style={{transform: [{rotate: expanded ? '180deg' : '0deg'}]}}>
          <AccordionArrowDown width={16} height={16} />
        </View>
      )}
    </>
  );
  const row = {
    direction: 'rtl',
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-end',
    gap: 8,
  } as const;
  return (
    <View style={{direction: 'ltr', alignItems: 'stretch', paddingTop: 4}}>
      {bio ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={label}
          aria-expanded={expanded}
          onPress={() => setExpanded(!expanded)}
          style={[row, {minHeight: 44}]}>
          {content}
        </Pressable>
      ) : (
        <View style={[row, {paddingVertical: 4}]}>{content}</View>
      )}
      {bio && expanded && (
        <Text
          style={[styles.instructorBio, {textAlign: 'right', marginBottom: 8}]}>
          {formatAuthoredDisplayText(bio)}
        </Text>
      )}
    </View>
  );
};

export const CourseAbout = ({details}: {details?: CourseDetails | null}) => (
  <View style={styles.aboutWrap}>
    {!!details?.description?.trim() && (
      <CourseDescription key={details.id} text={details.description} />
    )}
  </View>
);
