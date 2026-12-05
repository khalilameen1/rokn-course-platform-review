import React from 'react';
import Bookmark from 'lucide-react-native/icons/bookmark';
import {Palette} from '../../constants/designSystem';

/** The save glyph shared by the player rail and saved collections. */
export const BookmarkIcon = ({
  filled = false,
  size = 28,
  color = '#fff',
}: {
  filled?: boolean;
  size?: number;
  color?: string;
}) => (
  <Bookmark
    size={size}
    color={color}
    strokeWidth={1.8}
    fill={filled ? Palette.primary : 'none'}
  />
);
