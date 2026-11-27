import React from 'react';
import {Pressable, StyleSheet, Text} from 'react-native';
import {
  Container,
  Content,
  TAB_SCREEN_EDGES,
} from '../components/containers/Containers';
import AppErrorBoundary from '../components/ui/AppErrorBoundary';
import {StatusView} from '../components/ui/PremiumUI';
import {Accessibility, Palette, Type} from '../constants/designSystem';
import {learnerCopy} from '../constants/learnerCopy';
import {useReportStartupContentReady} from '../screens/appInitializer/StartupExperience';
import {isRootTabName} from './rootRoutes';

type Props = {
  children: React.ReactElement;
  onLeave?: () => void;
  route: {key: string; name: string};
};

const ScreenRecovery = ({
  name,
  retry,
  leave,
}: {
  name: string;
  retry: () => void;
  leave?: () => void;
}) => {
  useReportStartupContentReady(true);

  return (
    <Container
      edges={isRootTabName(name) ? TAB_SCREEN_EDGES : undefined}
      noPadding>
      <Content>
        <StatusView
          actionLabel={learnerCopy.retry}
          onAction={retry}
          state="error"
          title="حصلت مشكلة في الشاشة"
        />
        {leave && (
          <Pressable
            accessibilityLabel="رجوع"
            accessibilityRole="button"
            onPress={leave}
            style={styles.back}>
            <Text style={styles.backText}>رجوع</Text>
          </Pressable>
        )}
      </Content>
    </Container>
  );
};

export const ScreenRenderBoundary = ({children, onLeave, route}: Props) => (
  <AppErrorBoundary
    key={route.key}
    screen={{
      name: route.name,
      renderFallback: retry => (
        <ScreenRecovery name={route.name} retry={retry} leave={onLeave} />
      ),
    }}>
    {children}
  </AppErrorBoundary>
);

const styles = StyleSheet.create({
  back: {
    alignSelf: 'center',
    justifyContent: 'center',
    minHeight: Accessibility.minTouchTarget,
  },
  backText: {...Type.bodyStrong, color: Palette.textMuted},
});
