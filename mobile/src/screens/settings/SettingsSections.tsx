import {useTranslation} from 'react-i18next';
import React, {useMemo} from 'react';
import {StyleSheet, Text, View} from 'react-native';
import {SettingRow} from '../../components/settings/SettingRow';
import {
  Palette,
  Spacing,
  Type,
  textDirection,
} from '../../constants/designSystem';
import {
  buildSettingsSections,
  type SettingsSectionsProps,
} from './settingsData';

export const SettingsSections = (props: SettingsSectionsProps) => {
  const {t} = useTranslation();
  const sections = useMemo(() => buildSettingsSections(props, t), [props, t]);
  return (
    <>
      {sections.map(section => (
        <React.Fragment key={section.id}>
          {!(props.identityShown && section.id === 'account') && (
            <Text accessibilityRole="header" style={styles.heading}>
              {section.title}
            </Text>
          )}
          <View style={styles.group}>
            {section.rows
              .filter(
                row => !(props.identityShown && row.id === 'account.edit'),
              )
              .map(({id, ...row}) => (
                <SettingRow
                  showChevron={
                    ![
                      'account.logout',
                      'account.delete',
                      'learning.clear-history',
                    ].includes(id)
                  }
                  key={id}
                  {...row}
                />
              ))}
          </View>
        </React.Fragment>
      ))}
    </>
  );
};

const styles = StyleSheet.create({
  heading: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: Spacing.xl,
    marginBottom: Spacing.xs,
  },
  group: {
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.line,
    marginBottom: Spacing.sm,
  },
});
