import ChevronLeft from 'lucide-react-native/icons/chevron-left';
import Paperclip from 'lucide-react-native/icons/paperclip';
import React, {useState} from 'react';
import {Pressable, Text, View} from 'react-native';
import type {CourseLearningData} from '../../../components/VideoPlayer/types';
import {Palette} from '../../../constants/designSystem';
import styles from './styles';
import {CourseFiles} from '../../../components/VideoPlayer/feedSideBar/CourseFiles';
import {BottomSheetScrollView} from '@gorhom/bottom-sheet';
import {ActionSheet} from '../../../components/ui/ActionSheet';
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
        <Paperclip size={22} color="#a6bbd9" strokeWidth={1.6} />
        <Text
          style={[
            styles.tabText,
            {flex: 1, textAlign: 'right', color: Palette.text},
          ]}>
          ملفات الكورس
        </Text>
        <ChevronLeft size={17} color="#96a4b4" strokeWidth={1.5} />
      </Pressable>
      {opened && (
        <ActionSheet visible onClose={() => open(false)} closeLabel="إغلاق الملفات" heightPercent={75}>
            <BottomSheetScrollView
              contentContainerStyle={{padding: 20, paddingBottom: 36}}>
              <CourseFiles
                course={course}
                currentFeedKey={String(course.id)}
                attachments={course.attachments}
              />
            </BottomSheetScrollView>
        </ActionSheet>
      )}
    </>
  );
}
