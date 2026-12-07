import {
  createBottomTabNavigator,
  type BottomTabBarProps,
} from '@react-navigation/bottom-tabs';
import {NavigationContainer} from '@react-navigation/native';
import {createNativeStackNavigator} from '@react-navigation/native-stack';

import React from 'react';
import {StyleSheet, View} from 'react-native';

import {getReelsScreen} from './getReelsScreen';
import {goBackOrHome, navigationRef} from './rootNavigation';

import Home from '../screens/Home';
import type {
  RootNavigation,
  RootStackParamList,
  RootTabParamList,
} from './types';
import TabBar from '../components/TabBar';
import {
  flushPendingNotificationNavigation,
  setNotificationNavigationReady,
} from '../services/pushNotificationNavigation';
import {useReducedMotion} from '../hooks/useReducedMotion';
import {
  flushLateInitialDestination,
  markRoknNavigationReady,
  roknLinking,
} from './roknLinking';
import {useInterruptedJourneyRestore} from './useInterruptedJourneyRestore';
import {AuthenticatedScreenBoundary} from './AuthenticatedScreenBoundary';
import {ScreenRenderBoundary} from './ScreenRenderBoundary';
import {extractApiToken} from '../services/accountStorage';
import {useSelector} from 'react-redux';
import type {RootState} from '../store/store';
import {useReportStartupContentReady} from '../screens/appInitializer/StartupExperience';
import {openGuestLogin} from './journeyNavigation';
// React Navigation's getComponent defers module evaluation until the route
// is rendered. `lazy: true` alone only defers mounting: static imports still
// evaluated every offscreen screen before Home could draw.
const Stack = createNativeStackNavigator<RootStackParamList>();
const Tab = createBottomTabNavigator<RootTabParamList>();

// The native splash already owns the brand while initial linking resolves.
const NavigationFallback = () => <View style={styles.navigationFallback} />;
const styles = StyleSheet.create({
  navigationFallback: {flex: 1, backgroundColor: '#0B1628'},
});

const renderTabBar = (props: BottomTabBarProps) => <TabBar {...props} />;
const renderTabScreen = ({
  children,
  route,
}: React.ComponentProps<typeof ScreenRenderBoundary>) => (
  <ScreenRenderBoundary route={route}>{children}</ScreenRenderBoundary>
);

type AccountGate = {authenticated: boolean; sessionReady: boolean};

/**
 * Bottom navigation keeps every visited tab mounted (lazy until first visit),
 * like Instagram, YouTube and React Navigation's bottom-tab navigator: a tab
 * switch keeps scroll, state and data instead of refetching. Switches are
 * instant (`animation: 'none'`), and Android Back from another tab returns to
 * Home before leaving the app.
 */
const RootTabs = ({
  authenticated,
  navigation,
  sessionReady,
}: AccountGate & {navigation: RootNavigation}) => (
  <Tab.Navigator
    backBehavior="initialRoute"
    initialRouteName="Home"
    screenLayout={renderTabScreen}
    screenListeners={({route}) => ({
      // A guest's private tab opens the login sheet over the current tab and
      // returns to the chosen tab after login, without mounting its content.
      tabPress: event => {
        if (authenticated || route.name === 'Home') return;
        event.preventDefault();
        openGuestLogin(navigation, {name: route.name});
      },
    })}
    screenOptions={{animation: 'none', headerShown: false, lazy: true}}
    tabBar={renderTabBar}>
    <Tab.Screen name="Home" component={Home} />
    <Tab.Group
      screenLayout={({children, navigation: tabNavigation, route}) => (
        <ScreenRenderBoundary
          onLeave={() => tabNavigation.navigate('Home')}
          route={route}>
          <AuthenticatedScreenBoundary
            authenticated={authenticated}
            navigation={navigation}
            route={route}
            sessionReady={sessionReady}>
            {children}
          </AuthenticatedScreenBoundary>
        </ScreenRenderBoundary>
      )}>
      <Tab.Screen
        name="MyCorner"
        getComponent={() => require('../screens/MyCorner').default}
      />
      <Tab.Screen
        name="Wallet"
        getComponent={() => require('../screens/Wallet').default}
      />
      <Tab.Screen
        name="Profile"
        getComponent={() => require('../screens/Profile').default}
      />
    </Tab.Group>
  </Tab.Navigator>
);

const PublicScreenLayout = ({children}: React.PropsWithChildren) => {
  useReportStartupContentReady(true);
  return <>{children}</>;
};

const Stacks = ({sessionReady}: {sessionReady: boolean}) => {
  const reducedMotion = useReducedMotion();
  const authenticated = useSelector((state: RootState) =>
    Boolean(extractApiToken(state.auth.userData)),
  );

  return (
    <Stack.Navigator
      screenOptions={{
        animation: reducedMotion ? 'none' : 'default',
        headerShown: false,
        statusBarStyle: 'light',
      }}
      initialRouteName="Tabs"
      screenLayout={({children, navigation, route}) =>
        route.name === 'Tabs' ? children : (
          <ScreenRenderBoundary
            onLeave={() => goBackOrHome(navigation)}
            route={route}>
            <PublicScreenLayout>{children}</PublicScreenLayout>
          </ScreenRenderBoundary>
        )
      }>
      <Stack.Screen name="Tabs">
        {({navigation}) => (
          <RootTabs
            authenticated={authenticated}
            navigation={navigation}
            sessionReady={sessionReady}
          />
        )}
      </Stack.Screen>
      <Stack.Screen
        name="Login"
        getComponent={() => require('../screens/Login').default}
        options={{
          presentation: 'transparentModal',
          animation: reducedMotion ? 'none' : 'fade',
          contentStyle: {backgroundColor: 'transparent'},
          gestureEnabled: false,
        }}
      />
      <Stack.Screen
        name="Reels"
        getComponent={getReelsScreen}
      />
      <Stack.Screen
        name="CourseDetails"
        getComponent={() => require('../screens/CourseDetails').default}
      />
      <Stack.Screen
        name="AboutUs"
        getComponent={() => require('../screens/Informations/AboutUs').default}
      />
      <Stack.Screen
        name="PrivacyPolicy"
        getComponent={() => require('../screens/Informations/PrivacyPolicy').default}
      />
      <Stack.Screen
        name="TermsOfUse"
        getComponent={() => require('../screens/Informations/TermsOfUse').default}
      />
      <Stack.Screen
        name="ReturnsPolicy"
        getComponent={() => require('../screens/Informations/ReturnsPolicy').default}
      />
      <Stack.Screen
        name="Settings"
        getComponent={() => require('../screens/Settings').default}
      />
      <Stack.Group
        screenLayout={({children, navigation, route}) => (
          <ScreenRenderBoundary
            onLeave={() => goBackOrHome(navigation)}
            route={route}>
            <AuthenticatedScreenBoundary
              authenticated={authenticated}
              navigation={navigation}
              route={route}
              sessionReady={sessionReady}>
              {children}
            </AuthenticatedScreenBoundary>
          </ScreenRenderBoundary>
        )}>
        <Stack.Screen
          name="Feedback"
          getComponent={() => require('../screens/Feedback').default}
        />
        <Stack.Screen
          name="EditAccount"
          getComponent={() => require('../screens/EditAccount').default}
        />
        <Stack.Screen
          name="CourseCertificate"
          getComponent={() => require('../screens/CourseCertificate').default}
        />
        <Stack.Screen
          name="Notifications"
          getComponent={() => require('../screens/Notifications').default}
        />
        <Stack.Screen
          name="DeviceSessions"
          getComponent={() => require('../screens/DeviceSessions').default}
        />
        <Stack.Screen
          name="SavedLibrary"
          getComponent={() => require('../screens/SavedLibrary').default}
        />
      </Stack.Group>
    </Stack.Navigator>
  );
};

const Navigation = ({sessionReady}: {sessionReady: boolean}) => {
  const {run: restoreInterruptedJourney, sessionKey} =
    useInterruptedJourneyRestore();

  return (
    <NavigationContainer
      fallback={<NavigationFallback />}
      linking={roknLinking}
      onReady={() => {
        void restoreInterruptedJourney().finally(() => {
          markRoknNavigationReady();
          flushLateInitialDestination();
          setNotificationNavigationReady(true);
          void flushPendingNotificationNavigation();
        });
      }}
      ref={navigationRef}>
      <Stacks key={sessionKey} sessionReady={sessionReady} />
    </NavigationContainer>
  );
};

export default Navigation;
