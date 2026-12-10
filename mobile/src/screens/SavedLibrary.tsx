import {useRoute} from '@react-navigation/native';
import React from 'react';
import {KeyboardAvoidingView, Platform, StyleSheet} from 'react-native';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {Container} from '../components/containers/Containers';
import {ResponsiveFrame} from '../components/ui/PremiumUI';
import HeaderWithBack from '../components/view/HeaderWithBack';
import {Spacing} from '../constants/designSystem';
import type {RootRoute} from '../navigation/types';
import SavedVideos from './savedLibrary/SavedVideos';

/** The full saved library, opened from ركني or an old profile/saved link. */
export default function SavedLibrary() {
  const insets = useSafeAreaInsets();
  // A ركني collection card opens its list; links and login returns open all.
  const folderId = useRoute<RootRoute<'SavedLibrary'>>().params?.folderId;

  return (
    <Container noPadding>
      <KeyboardAvoidingView
        behavior="padding"
        enabled={Platform.OS === 'android'}
        style={styles.flex}>
        <ResponsiveFrame style={styles.flex}>
          <SavedVideos
            header={<HeaderWithBack title="المحفوظات" />}
            initialFolderId={folderId}
            key={folderId ?? 'all'}
            paddingBottom={Math.max(Spacing.section, insets.bottom + Spacing.xl)}
          />
        </ResponsiveFrame>
      </KeyboardAvoidingView>
    </Container>
  );
}

const styles = StyleSheet.create({flex: {flex: 1}});
