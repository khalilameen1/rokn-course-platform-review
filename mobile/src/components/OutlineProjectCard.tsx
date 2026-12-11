/*
 * Heroicons clipboard-document-list SVG.
 * Copyright (c) Tailwind Labs, Inc.
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */
import {Disclosure} from './ui/Disclosure';
import React, {useState} from 'react';
import {Pressable, StyleSheet, Text, View} from 'react-native';
import Svg, {Path} from 'react-native-svg';
import {Palette, Type, textDirection} from '../constants/designSystem';
import {formatAuthoredDisplayText} from '../constants/arabicFormatting';

type Props = {
  title: string;
  requirements: string;
  status?: string;
  actionLabel?: string;
  disabled?: boolean;
  onSubmit: () => void;
};
export default function OutlineProjectCard({
  title,
  requirements,
  status,
  actionLabel = 'تسليم المشروع',
  disabled = false,
  onSubmit,
}: Props) {
  const [expanded, setExpanded] = useState(false);
  return (
    <View style={st.card}>
      <Disclosure
        expanded={expanded}
        onPress={() => setExpanded(value => !value)}
        accessibilityLabel={formatAuthoredDisplayText(title)}
        title="مشروع عملي"
        titleStyle={st.eyebrow}
        descriptionStyle={st.title}
        descriptionNumberOfLines={0}
        description={
          <>
            {formatAuthoredDisplayText(title)}
            {!!status && (
              <Text style={st.caption}>
                {'\n'}
                {status}
              </Text>
            )}
            {!expanded && <Text style={st.caption}>{'\n'}شوف المطلوب</Text>}
          </>
        }
        left={() => (
          <View style={st.icon}>
            <Svg width={24} height={24} viewBox="0 0 24 24" accessible={false}>
              {/* Heroicons clipboard-document-list, MIT (Tailwind Labs). */}
              <Path
                d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25ZM6.75 12h.008v.008H6.75V12Zm0 3h.008v.008H6.75V15Zm0 3h.008v.008H6.75V18Z"
                fill="none"
                stroke="#f1b89f"
                strokeWidth={1.5}
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </Svg>
          </View>
        )}>
        <View style={st.detail}>
          <Text style={st.title}>المطلوب</Text>
          <Text style={st.body}>
            {requirements.trim() || 'تفاصيل المشروع غير متاحة حاليًا'}
          </Text>
          <Pressable
            accessibilityRole="button"
            accessibilityState={{disabled}}
            disabled={disabled}
            onPress={onSubmit}
            style={[st.button, disabled && st.disabled]}>
            <Text style={st.label}>{actionLabel}</Text>
          </Pressable>
        </View>
      </Disclosure>
    </View>
  );
}
const st = StyleSheet.create({
  card: {
    marginVertical: 8,
    padding: 13,
    borderRadius: 13,
    borderWidth: 1,
    borderColor: '#354151',
    backgroundColor: '#192230',
  },
  icon: {
    backgroundColor: '#332b30',
    width: 40,
    height: 40,
    borderRadius: 10,
    alignItems: 'center',
    justifyContent: 'center',
  },
  eyebrow: {...Type.caption, ...textDirection, color: '#f1b89f'},
  title: {...Type.bodyStrong, ...textDirection, color: Palette.text},
  caption: {...Type.caption, ...textDirection, color: Palette.textMuted},
  detail: {
    paddingLeft: 0,
    paddingStart: 0,
    marginTop: 12,
    paddingTop: 12,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderColor: Palette.line,
  },
  body: {
    ...Type.body,
    ...textDirection,
    color: Palette.textMuted,
    marginBottom: 12,
  },
  button: {
    alignSelf: 'flex-start',
    backgroundColor: '#624032',
    minHeight: 44,
    paddingHorizontal: 16,
    justifyContent: 'center',
    borderWidth: 1,
    borderColor: '#90634e',
    borderRadius: 9,
  },
  disabled: {opacity: 0.55},
  label: {...Type.bodyStrong, color: '#fff1e9'},
});
