import React, {useEffect, useRef, useState} from 'react';
import {Modal, Pressable, Text, View} from 'react-native';
import Carousel, {
  type ICarouselInstance,
} from 'react-native-reanimated-carousel';
import {SafeAreaView} from 'react-native-safe-area-context';
import {ResumableZoom} from 'react-native-zoom-toolkit';
import {GestureHandlerRootView} from 'react-native-gesture-handler';
import {useSharedValue} from 'react-native-reanimated';
import {scheduleOnRN} from 'react-native-worklets';
import Video from 'react-native-video';
import {RasterImage} from '../../../components/ui/RasterImage';
import type {PortfolioMedia} from '../../../services/roknApi';
import type {Project} from './portfolioModel';
import {galleryStyles as styles} from './galleryStyles';

type Props = {
  project: Project;
  selected?: PortfolioMedia | null;
  active: boolean;
  onSelect: (media: PortfolioMedia) => void;
  onError: (media: PortfolioMedia) => void;
  onLoad: (media: PortfolioMedia) => void;
};

export function PortfolioMediaPager(props: Props) {
  const {project, selected, active, onError, onLoad, onSelect} = props;
  const items = project.media.filter(item => item.uri);
  const index = Math.max(
    0,
    items.findIndex(item => item.id === selected?.id),
  );
  const list = useRef<ICarouselInstance>(null);
  const [width, setWidth] = useState(0);
  const [viewport, setViewport] = useState({width: 0, height: 0});
  const [expanded, setExpanded] = useState(false);
  const [magnified, setMagnified] = useState(false);
  const zoomed = useSharedValue(false);
  const fullScreen = expanded && active && items.length > 0;
  useEffect(() => {
    if (!active || !items.length) setExpanded(false);
    if (!fullScreen) {
      zoomed.value = false;
      setMagnified(false);
    }
  }, [active, items.length, fullScreen, zoomed]);
  useEffect(() => {
    if (list.current && list.current.getCurrentIndex() !== index) {
      list.current.scrollTo({index, animated: false});
    }
  }, [index, fullScreen]);

  if (!items.length) {
    return (
      <RasterImage
        accessible={false}
        source={project.cover}
        style={styles.detailCover}
      />
    );
  }
  const size = fullScreen ? viewport : {width, height: width / 1.5};
  function closeFullscreen() {
    const visible = items[list.current?.getCurrentIndex() ?? index];
    if (visible && visible.id !== selected?.id) onSelect(visible);
    setExpanded(false);
  }
  const pager = size.width > 0 && size.height > 0 && (
    <Carousel
      ref={list}
      width={size.width}
      height={size.height}
      loop={false}
      data={items}
      defaultIndex={index}
      enabled={!fullScreen || !magnified}
      onSnapToItem={at => {
        if (items[at] && items[at].id !== selected?.id) onSelect(items[at]);
      }}
      onConfigurePanGesture={gesture =>
        gesture.maxPointers(1).activeOffsetX([-12, 12]).failOffsetY([-12, 12])
      }
      renderItem={({item}) => {
        const current = item.id === items[index].id;
        const style = fullScreen ? size : styles.detailCover;
        if (item.type === 'video' && current) {
          return (
            <Video
              controls
              paused={!active}
              resizeMode="contain"
              source={{uri: item.uri!}}
              style={style}
              onError={() => onError(item)}
              onReadyForDisplay={() => onLoad(item)}
            />
          );
        }
        const photo = item.type === 'image';
        const image = (
          <RasterImage
            accessible={false}
            importantForAccessibility="no"
            resizeMethod="resize"
            progressiveRenderingEnabled
            resizeMode={fullScreen ? 'contain' : 'cover'}
            source={
              photo
                ? {uri: item.uri}
                : item.thumbnailUri
                ? {uri: item.thumbnailUri}
                : project.cover
            }
            onLoad={photo ? () => onLoad(item) : undefined}
            onError={photo ? () => onError(item) : undefined}
            style={style}
          />
        );
        if (fullScreen && photo && current) {
          return (
            <ResumableZoom
              maxScale={4}
              panEnabled={magnified}
              onUpdate={({scale}) => {
                'worklet';
                const next = scale > 1;
                if (next !== zoomed.value) {
                  zoomed.value = next;
                  scheduleOnRN(setMagnified, next);
                }
              }}>
              {image}
            </ResumableZoom>
          );
        }
        if (fullScreen || !photo) return image;
        return (
          <Pressable
            accessibilityRole="imagebutton"
            accessibilityLabel="تكبير الصورة"
            onPress={() => {
              if (item.id !== selected?.id) onSelect(item);
              setExpanded(true);
            }}>
            {image}
          </Pressable>
        );
      }}
    />
  );

  return (
    <View
      style={{aspectRatio: 1.5}}
      onLayout={event => setWidth(event.nativeEvent.layout.width)}>
      {fullScreen ? (
        <Modal visible onRequestClose={closeFullscreen}>
          <SafeAreaView
            accessibilityViewIsModal
            style={{flex: 1, backgroundColor: '#000'}}>
            <Pressable
              accessibilityRole="button"
              onPress={closeFullscreen}
              style={{alignSelf: 'flex-end', padding: 16}}>
              <Text style={{color: 'white'}}>إغلاق</Text>
            </Pressable>
            <GestureHandlerRootView
              style={{flex: 1}}
              onLayout={({
                nativeEvent: {
                  layout: {width: viewportWidth, height},
                },
              }) =>
                setViewport(previous =>
                  previous.width === viewportWidth && previous.height === height
                    ? previous
                    : {width: viewportWidth, height},
                )
              }>
              {pager}
            </GestureHandlerRootView>
          </SafeAreaView>
        </Modal>
      ) : (
        pager
      )}
    </View>
  );
}
