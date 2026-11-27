import React from 'react';
import {Text, View} from 'react-native';
import {SectionHeading} from '../../components/ui/PremiumUI';
import {formatArabicCount} from '../../constants/arabicFormatting';
import {styles} from './styles';

type WeekDay = {key: string; day: string; complete: boolean};

const dayCount = (days: number) =>
  formatArabicCount(days, {
    one: 'يوم واحد',
    two: 'يومين',
    few: 'أيام',
    many: 'يوم',
    other: 'يوم',
  });

export const WeeklyRhythm = ({
  daysUntilReward,
  currentStreak,
  week,
}: {
  daysUntilReward?: number;
  currentStreak: number;
  week: WeekDay[];
}) => (
  <>
    <SectionHeading style={styles.section} title="أيام دخولك" />
    <View style={styles.rhythmCard}>
      <View style={styles.streakTop}>
        <View style={styles.streakCopy}>
          <Text style={styles.streakTitle}>
            {currentStreak
              ? `دخلت رُكن ${dayCount(currentStreak)}${
                  currentStreak > 1 ? ' ورا بعض' : ''
                }`
              : 'لم تسجّل دخولًا اليوم'}
          </Text>
          {!!daysUntilReward && (
            <Text style={styles.streakHint}>
              {`باقي ${dayCount(daysUntilReward)} على مكافأة الاستمرارية`}
            </Text>
          )}
        </View>
      </View>
      <View style={styles.weekRow}>
        {week.map(item => (
          <View
            accessible
            accessibilityLabel={`${item.day}، ${
              item.complete ? 'تم تسجيل الدخول' : 'لم يُسجّل دخول'
            }`}
            key={item.key}
            style={styles.day}>
            <View style={[styles.dayMark, item.complete && styles.dayComplete]}>
              <Text
                style={[
                  styles.dayMarkText,
                  item.complete && styles.dayMarkTextComplete,
                ]}>
                {item.complete ? '✓' : ''}
              </Text>
            </View>
            <Text style={styles.dayLabel}>{item.day}</Text>
          </View>
        ))}
      </View>
    </View>
  </>
);
