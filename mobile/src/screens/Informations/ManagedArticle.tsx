import React from 'react';
import {Alert, useWindowDimensions} from 'react-native';
import RenderHTML, {type RenderersProps} from 'react-native-render-html';
import {Palette} from '../../constants/designSystem';
import {openExternalUrlOnce} from '../../services/systemActions';

const bodyStyle = {color: Palette.text, direction: 'rtl', textAlign: 'right'} as const;
const disabledElements = ['img', 'iframe', 'script', 'style', 'video', 'audio', 'form'];
const renderersProps: Partial<RenderersProps> = {
  a: {onPress: (_, href) => {
    if (/^https?:\/\//i.test(href)) {
      void openExternalUrlOnce(href).catch(() => Alert.alert('تعذّر فتح الرابط'));
    }
  }},
};

export function ManagedArticle({html}: {html: string}) {
  const {width} = useWindowDimensions();
  return <RenderHTML source={{html}} contentWidth={Math.min(width, 720)}
    baseStyle={bodyStyle} ignoredDomTags={disabledElements} renderersProps={renderersProps} />;
}
