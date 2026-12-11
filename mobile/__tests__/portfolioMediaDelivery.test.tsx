import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {Modal, View} from 'react-native';
import Carousel from 'react-native-reanimated-carousel';
import {GestureHandlerRootView} from 'react-native-gesture-handler';
import {ResumableZoom} from 'react-native-zoom-toolkit';
import Video from 'react-native-video';
import {RasterImage} from '../src/components/ui/RasterImage';
import {PortfolioMediaPager} from '../src/screens/Profile/gallery/PortfolioMediaPager';
import {toPortfolioProject} from '../src/screens/Profile/gallery/portfolioModel';
import type {PortfolioMedia} from '../src/services/roknApi';

jest.mock('react-native-zoom-toolkit', () => ({ResumableZoom: 'ZoomPhoto'}));
jest.mock('react-native-reanimated-carousel', () => {
  const ReactModule = require('react');
  return ReactModule.forwardRef(
    (
      {
        data,
        renderItem,
        defaultIndex,
      }: {
        data: PortfolioMedia[];
        renderItem: (item: {item: PortfolioMedia}) => React.ReactNode;
        defaultIndex: number;
      },
      ref: React.Ref<unknown>,
    ) => {
      const position = ReactModule.useRef(defaultIndex);
      ReactModule.useImperativeHandle(ref, () => ({
        getCurrentIndex: () => position.current,
        scrollTo: ({index}: {index: number}) => {
          position.current = index;
        },
      }));
      return data.map(item => (
        <ReactModule.Fragment key={item.id}>
          {renderItem({item})}
        </ReactModule.Fragment>
      ));
    },
  );
});
jest.mock('react-native-video', () => 'Video');
jest.mock('../src/components/ui/RasterImage', () => ({
  RasterImage: 'RasterImage',
}));

it('keeps the selected file and its delivery callbacks through full-screen photos and video', async () => {
  const photo: PortfolioMedia = {
    id: 'photo',
    type: 'image',
    uri: 'https://cdn.example/photo',
    status: 'ready',
  };
  const clip: PortfolioMedia = {
    id: 'clip',
    type: 'video',
    uri: 'https://cdn.example/clip',
    status: 'ready',
  };
  const last = {...photo, id: 'last', uri: 'https://cdn.example/last'};
  const project = toPortfolioProject({
    id: 'work',
    title: 'Work',
    summary: '',
    featured: false,
    tools: [],
    media: [photo, clip, last],
    publicationState: 'published',
    expectedMediaCount: 3,
    uploadedMediaCount: 3,
  });
  const onError = jest.fn();
  const onLoad = jest.fn();
  function ProjectDetail() {
    const [selected, onSelect] = React.useState(photo);
    return (
      <PortfolioMediaPager
        project={project}
        selected={selected}
        onSelect={onSelect}
        active
        onLoad={onLoad}
        onError={onError}
      />
    );
  }
  let view!: TestRenderer.ReactTestRenderer;
  const carousel = () => view.root.findByType(Carousel);
  const snap = async (index: number) => {
    await act(async () => carousel().props.onSnapToItem(index));
  };
  const open = async (item: PortfolioMedia) => {
    const [button] = view.root.findAll(
      node =>
        node.props.accessibilityLabel === 'تكبير الصورة' &&
        typeof node.props.onPress === 'function' &&
        node.findByType(RasterImage).props.source.uri === item.uri,
    );
    await act(async () => button.props.onPress());
    await act(async () =>
      view.root.findByType(GestureHandlerRootView).props.onLayout({
        nativeEvent: {layout: {width: 360, height: 640}},
      }),
    );
  };
  const close = async () => {
    await act(async () => view.root.findByType(Modal).props.onRequestClose());
  };
  try {
    await act(async () => {
      view = TestRenderer.create(<ProjectDetail />);
    });
    await act(async () =>
      view.root
        .findByType(View)
        .props.onLayout({nativeEvent: {layout: {width: 360}}}),
    );
    await open(photo);
    expect(
      carousel().props.data.map((item: PortfolioMedia) => item.id),
    ).toEqual(['photo', 'clip', 'last']);
    view.root.findByType(ResumableZoom).findByType(RasterImage).props.onError();
    await snap(1);
    const player = view.root.findByType(Video);
    expect(player.props.source.uri).toBe(clip.uri);
    expect(player.props.controls).toBe(true);
    expect(player.props.paused).toBe(false);
    player.props.onError();
    player.props.onReadyForDisplay();
    expect(onError.mock.calls).toEqual([[photo], [clip]]);
    expect(onLoad).toHaveBeenCalledWith(clip);
    await snap(2);
    expect(view.root.findAllByType(Video)).toHaveLength(0);
    expect(
      view.root.findByType(ResumableZoom).findByType(RasterImage).props.source
        .uri,
    ).toBe(last.uri);
    await close();
    expect(carousel().props.defaultIndex).toBe(2);
    await open(last);
    expect(carousel().props.defaultIndex).toBe(2);
    await snap(1);
    await close();
    expect(carousel().props.defaultIndex).toBe(1);
    expect(view.root.findByType(Video).props.source.uri).toBe(clip.uri);
  } finally {
    await act(async () => view?.unmount());
  }
});
