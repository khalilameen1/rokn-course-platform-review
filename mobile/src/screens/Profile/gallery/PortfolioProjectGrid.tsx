import React, {useCallback, useMemo, useState} from 'react';
import {
  FlatList,
  Pressable,
  Text,
  View,
  type ListRenderItem,
} from 'react-native';
import {ResponsiveFrame} from '../../../components/ui/PremiumUI';
import {RasterImage as Image} from '../../../components/ui/RasterImage';
import {Spacing} from '../../../constants/designSystem';

import {formatAuthoredDisplayText} from '../../../constants/arabicFormatting';
import {
  fallbackPortfolioCover,
  portfolioProjectCoverUri,
  type Project,
} from './portfolioModel';
import {portfolioPublicationDisposition} from '../portfolioState';
import {galleryStyles as styles} from './galleryStyles';

type Props = {
  fontScale: number;
  gap: number;
  header?: React.ReactNode;
  footer?: React.ReactNode;
  onCoverError: (project: Project) => void;
  onCoverLoad: (project: Project) => void;
  onOpen: (project: Project) => void;
  projects: Project[];
};

const rowKey = (row: Project[]) => row[0].id;

export const PortfolioProjectGrid = ({
  fontScale,
  gap,
  header,
  footer,
  onCoverError,
  onCoverLoad,
  onOpen,
  projects,
}: Props) => {
  const [availableWidth, setAvailableWidth] = useState(0);
  // The frame and safe area own the gutters. Measure the space this grid
  // actually receives instead of reconstructing it from the window width.
  const minimumCardWidth = 300 * Math.max(1, Math.min(fontScale, 1.5));
  const columns = Math.max(
    1,
    Math.min(3, Math.floor((availableWidth + gap) / (minimumCardWidth + gap))),
  );
  const cardWidth =
    availableWidth > 0
      ? (availableWidth - gap * (columns - 1)) / columns
      : '100%';
  // One virtual row can hold several cards. Changing the number of columns
  // never remounts the list or its header when a window is resized.
  const rows = useMemo(
    () =>
      Array.from({length: Math.ceil(projects.length / columns)}, (_, row) =>
        projects.slice(row * columns, (row + 1) * columns),
      ),
    [columns, projects],
  );

  const renderRow = useCallback<ListRenderItem<Project[]>>(
    ({item, index}) => (
      <ResponsiveFrame>
        <View
          style={[
            styles.grid,
            {gap, marginTop: index === 0 ? Spacing.md : gap},
          ]}>
          {item.map(project => {
            const processing = portfolioPublicationDisposition(project) === 'retry';
            const remoteCoverUri = portfolioProjectCoverUri(project);
            return (
              <Pressable
                accessibilityLabel={`فتح مشروع ${project.title}`}
                accessibilityHint={processing ? 'جارٍ تجهيز الفيديو' : undefined}
                accessibilityRole="button"
                key={project.id}
                onPress={() => onOpen(project)}
                style={({pressed}) => [
                  styles.projectCard,
                  {width: cardWidth},
                  pressed && styles.pressed,
                ]}>
                <Image
                  onError={
                    remoteCoverUri ? () => onCoverError(project) : undefined
                  }
                  onLoad={
                    remoteCoverUri ? () => onCoverLoad(project) : undefined
                  }
                  progressiveRenderingEnabled
                  resizeMethod="resize"
                  resizeMode={
                    project.cover === fallbackPortfolioCover
                      ? 'contain'
                      : 'cover'
                  }
                  source={project.cover}
                  style={styles.cover}
                />
                <View style={styles.projectCopy}>
                  <Text style={styles.projectTitle}>
                    {formatAuthoredDisplayText(project.title)}
                  </Text>
                  <Text numberOfLines={2} style={styles.projectSummary}>
                    {formatAuthoredDisplayText(project.summary)}
                  </Text>
                  {processing && (
                    <Text accessibilityLiveRegion="polite" style={styles.projectSkills}>جارٍ تجهيز الفيديو</Text>
                  )}
                  {!!project.tools.length && (
                    <Text style={styles.projectSkills}>
                      {project.tools
                        .slice(0, 2)
                        .map(formatAuthoredDisplayText)
                        .join(' · ')}
                    </Text>
                  )}
                  {(project.hidden || project.featured) && (
                    <Text style={styles.projectSkills}>
                      {project.hidden ? 'مخفي من الرابط' : 'مثبت في الأول'}
                    </Text>
                  )}
                </View>
              </Pressable>
            );
          })}
        </View>
      </ResponsiveFrame>
    ),
    [cardWidth, gap, onCoverError, onCoverLoad, onOpen],
  );

  return (
    <FlatList
      automaticallyAdjustKeyboardInsets
      contentContainerStyle={styles.galleryContent}
      contentInsetAdjustmentBehavior="automatic"
      data={rows}
      initialNumToRender={4}
      keyboardDismissMode="interactive"
      keyboardShouldPersistTaps="handled"
      keyExtractor={rowKey}
      ListFooterComponent={
        footer ? <ResponsiveFrame>{footer}</ResponsiveFrame> : null
      }
      ListHeaderComponent={
        <ResponsiveFrame>
          <View
            onLayout={event =>
              setAvailableWidth(event.nativeEvent.layout.width)
            }
            style={styles.galleryMeasurement}
            testID="portfolio-grid-frame">
            {header}
          </View>
        </ResponsiveFrame>
      }
      maxToRenderPerBatch={4}
      removeClippedSubviews={false}
      renderItem={renderRow}
      style={styles.galleryList}
      windowSize={5}
    />
  );
};
