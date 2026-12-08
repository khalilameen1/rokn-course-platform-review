import {displayFolderName, limitSavedFolderName, WATCH_LATER_LABEL} from '../../components/VideoPlayer/courseLearning/savedFolderNames';
import {savedActionError} from '../../components/VideoPlayer/courseLearning/savedActionError';
import React, {useState} from 'react';
import {Pressable, Text, TextInput, View} from 'react-native';
import {AddNewGroupIcon} from '../../assets/SVG';
import {BookmarkIcon} from '../../components/ui/BookmarkIcon';
import {SectionHeading} from '../../components/ui/PremiumUI';
import {
  formatArabicCount,
  formatAuthoredDisplayText,
} from '../../constants/arabicFormatting';
import {Palette} from '../../constants/designSystem';
import {styles} from './styles';
import type {SavedCollection, SavedPreviewStatus} from './useSavedPreview';

type Props = {
  collections: SavedCollection[];
  onOpenAll: () => void;
  onOpenCollection: (id: string) => void;
  onOpenDefault: () => void;
  onCreate: (name: string) => Promise<void>;
  status: SavedPreviewStatus;
};
export const formatSavedLessonsCount = (count: number) =>
  formatArabicCount(count, {
    zero: 'فارغة',
    one: 'درس واحد',
    two: 'درسين',
    few: 'دروس',
    many: 'درس',
    other: 'درس',
  });
const row = {
  direction: 'rtl',
  flexDirection: 'row',
  alignItems: 'center',
  gap: 12,
  minHeight: 54,
  paddingHorizontal: 12,
} as const;
export function SavedPreview({
  collections,
  onOpenAll,
  onOpenCollection,
  onOpenDefault,
  onCreate,
  status,
}: Props) {
  const [editing, setEditing] = useState(false);
  const [name, setName] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const defaultList = collections.find(c => c.watchLater);
  const custom = collections.filter(c => !c.watchLater);
  async function create() {
    const value = name.trim();
    if (!value || busy) return;
    setBusy(true);
    try {
      await onCreate(value);
      setName('');
      setEditing(false);
      setError('');
    } catch (cause) {
      setError(savedActionError(cause, 'تعذّر إنشاء القائمة'));
    } finally {
      setBusy(false);
    }
  }
  const item = (
    key: string,
    title: string,
    count: number | undefined,
    open: () => void,
  ) => (
    <Pressable
      key={key}
      accessibilityRole="button"
      accessibilityLabel={
        count === undefined
          ? title
          : [title, formatSavedLessonsCount(count)].join('، ')
      }
      onPress={open}
      style={({pressed}) => [row, pressed && styles.pressed]}>
      <BookmarkIcon color={Palette.textMuted} size={19} />
      <Text numberOfLines={2} style={[styles.courseTitle, {flex: 1}]}>
        {title}
      </Text>
      {count !== undefined && (
        <Text style={styles.savedHint}>{formatSavedLessonsCount(count)}</Text>
      )}
    </Pressable>
  );
  if (status === 'loading') return null;
  return (
    <View>
      <SectionHeading
        title="محفوظاتك"
        style={styles.section}
        actionLabel={editing ? 'إلغاء' : 'إنشاء قائمة جديدة'}
        actionIcon={
          <View style={{transform: [{rotate: editing ? '45deg' : '0deg'}]}}>
            <AddNewGroupIcon width={28} height={28} />
          </View>
        }
        onAction={() => {
          setEditing(!editing);
          setName('');
          setError('');
        }}
      />
      {editing && (
        <View
          style={[row, {backgroundColor: Palette.surface, borderRadius: 10}]}>
          <TextInput
            accessibilityLabel="اسم القائمة"
            autoFocus
            value={name}
            placeholder="اسم القائمة"
            placeholderTextColor={Palette.textMuted}
            onSubmitEditing={() => void create()}
            onChangeText={text => setName(limitSavedFolderName(text))}
            style={[
              styles.courseTitle,
              {flex: 1, color: Palette.text, textAlign: 'right', minHeight: 44},
            ]}
          />
          <Pressable
            accessibilityRole="button"
            disabled={!name.trim() || busy}
            onPress={() => void create()}>
            <Text
              style={[
                styles.courseTitle,
                {color: Palette.primaryTint, opacity: name.trim() ? 1 : 0.5},
              ]}>
              إنشاء
            </Text>
          </Pressable>
        </View>
      )}
      {!!error && (
        <Text accessibilityRole="alert" style={styles.savedHint}>
          {error}
        </Text>
      )}
      <View
        style={{
          backgroundColor: Palette.surface,
          borderRadius: 12,
          marginTop: 6,
        }}>
        {status === 'ready' &&
          item(
            'default',
            WATCH_LATER_LABEL,
            defaultList?.lessonsCount ?? (defaultList ? undefined : 0),
            () =>
              defaultList
                ? onOpenCollection(defaultList.id)
                : onOpenDefault(),
          )}
        {custom.slice(0, 2).map(c => (
          <View
            key={c.id}
            style={{borderTopColor: Palette.surfacePressed, borderTopWidth: 1}}>
            {item(c.id, formatAuthoredDisplayText(displayFolderName(c.name)), c.lessonsCount, () =>
              onOpenCollection(c.id),
            )}
          </View>
        ))}
        {(custom.length > 2 || status === 'error') && (
          <Pressable style={row} accessibilityRole="button" onPress={onOpenAll}>
            <Text style={styles.courseTitle}>
              {status === 'error' ? 'فتح المحفوظات' : 'كل القوائم'}
            </Text>
          </Pressable>
        )}
      </View>
    </View>
  );
}
