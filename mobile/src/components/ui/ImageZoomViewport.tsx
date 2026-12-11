import React, {useState} from 'react';
import {GestureHandlerRootView} from 'react-native-gesture-handler';
import {ResumableZoom} from 'react-native-zoom-toolkit';

type Size = {width: number; height: number};

export function ImageZoomViewport({children}: {
  children: (viewport: Size) => React.ReactElement;
}) {
  const [size, setSize] = useState<Size>({width: 0, height: 0});
  return (
    <GestureHandlerRootView
      style={{flex: 1, alignSelf: 'stretch'}}
      onLayout={({nativeEvent: {layout: {width, height}}}) =>
        setSize(current => current.width === width && current.height === height
          ? current : {width, height})
      }>
      {size.width > 0 && size.height > 0 && (
        <ResumableZoom maxScale={4}>
          {children(size)}
        </ResumableZoom>
      )}
    </GestureHandlerRootView>
  );
}
