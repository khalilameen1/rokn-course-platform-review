import React, {useState} from 'react';
import {Pressable, Text, View} from 'react-native';
import Svg, {Path} from 'react-native-svg';
import type {CourseLearningData} from '../../../components/VideoPlayer/types';
import {Palette} from '../../../constants/designSystem';
import styles from './styles';
import {CourseFiles} from '../../../components/VideoPlayer/feedSideBar/CourseFiles';
import {Modal, ScrollView} from 'react-native';
export function ContentFiles({course}: {course: CourseLearningData | null}) {
  const [opened, open] = useState(false);
  if (!course?.attachments?.length) return null;
  return (
    <>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel="ملفات الكورس"
        onPress={() => open(true)}
        style={{
          direction: 'rtl',
          flexDirection: 'row',
          alignItems: 'center',
          minHeight: 54,
          gap: 10,
          borderBottomWidth: 1,
          borderBottomColor: Palette.lineSoft,
        }}>
        <Svg width={22} height={22} viewBox="0 0 24 24">
          <Path
            d="M21.4 11.6 12 21a6 6 0 0 1-8.5-8.5L14.3 1.8a4 4 0 0 1 5.7 5.7L9.9 17.6a2 2 0 0 1-2.8-2.8l9-9"
            stroke="#a6bbd9"
            fill="none"
            strokeWidth={1.6}
            strokeLinejoin="round"
          />
        </Svg>
        <Text
          style={[
            styles.tabText,
            {flex: 1, textAlign: 'right', color: Palette.text},
          ]}>
          ملفات الكورس
        </Text>
        <Svg width={17} height={17} viewBox="0 0 20 20">
          <Path
            d="m12 4-6 6 6 6"
            stroke="#96a4b4"
            fill="none"
            strokeWidth={1.5}
          />
        </Svg>
      </Pressable>
      {opened && (
        <Modal transparent visible onRequestClose={() => open(false)}>
          <View
            accessibilityViewIsModal
            style={{
              flex: 1,
              justifyContent: 'flex-end',
              backgroundColor: 'rgba(0,0,0,.55)',
            }}>
            <Pressable
              style={{flex: 1}}
              accessibilityRole="button"
              accessibilityLabel="إغلاق الملفات"
              onPress={() => open(false)}
            />
            <ScrollView
              style={{
                maxHeight: '75%',
                flexGrow: 0,
                backgroundColor: Palette.surface,
                borderTopLeftRadius: 20,
                borderTopRightRadius: 20,
              }}
              contentContainerStyle={{padding: 20, paddingBottom: 36}}>
              <CourseFiles
                course={course}
                currentFeedKey={String(course.id)}
                attachments={course.attachments}
              />
            </ScrollView>
          </View>
        </Modal>
      )}
    </>
  );
}
