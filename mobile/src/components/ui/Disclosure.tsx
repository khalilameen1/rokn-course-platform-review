import React from 'react';
import {List} from 'react-native-paper';
import {AccordionArrowDown, AccordionArrowUp} from '../../assets/SVG';
import {rtlRowStyle} from '../../constants/designSystem';

const theme = {colors: {background: 'transparent'}};
const arrow = ({isExpanded}: {isExpanded: boolean}) => {
  const Icon = isExpanded ? AccordionArrowUp : AccordionArrowDown;
  return <Icon width={18} height={18} accessible={false} />;
};

export function Disclosure(props: React.ComponentProps<typeof List.Accordion>) {
  return (
    <List.Accordion
      theme={theme}
      containerStyle={rtlRowStyle}
      titleNumberOfLines={0}
      right={arrow}
      {...props}
    />
  );
}
