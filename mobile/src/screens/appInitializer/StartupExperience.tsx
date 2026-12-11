import {useReducedMotion} from '../../hooks/useReducedMotion';
import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';
import {setOptions, hide as hideNativeSplash} from 'expo-splash-screen';
import {useIsFocused} from '@react-navigation/native';
import {createHomePresentationSession} from './homePresentationSession';

type StartupContextValue = {
  sessionReady: boolean;
  readyForPrompts: boolean;
  initialContentReady: () => void;
  showLoadingHome: () => void;
  presentationSession: ReturnType<typeof createHomePresentationSession>;
};
const StartupContext = createContext<StartupContextValue | null>(null);
export const useStartupExperience = () => useContext(StartupContext);

/** A slow catalogue can finish on the mounted Home screen after the splash budget. */
export const useHomeStartupHandoff = (focused: boolean, loading: boolean) => {
  const startup = useStartupExperience();
  const reportReady = startup?.initialContentReady;
  const showLoading = startup?.showLoadingHome;
  useEffect(() => {
    if (!focused) return;
    if (!loading) {
      reportReady?.();
      return;
    }
    if (!showLoading) return;
    const timeout = setTimeout(showLoading, 6000);
    return () => clearTimeout(timeout);
  }, [focused, loading, reportReady, showLoading]);
};

/** Only a committed, focused destination can release the native splash. */
export const useReportStartupContentReady = (ready: boolean) => {
  const focused = useIsFocused();
  const report = useStartupExperience()?.initialContentReady;
  useEffect(() => {
    if (focused && ready) report?.();
  }, [focused, ready, report]);
};

export const StartupExperience = ({
  children,
  sessionReady,
}: {
  children: React.ReactNode;
  sessionReady: boolean;
}) => {
  const [contentReady, setContentReady] = useState(false);
  const reducedMotion = useReducedMotion();
  const releaseStarted = useRef(false);
  const presentationSession = useRef(createHomePresentationSession()).current;
  const release = useCallback(() => {
    if (releaseStarted.current) return;
    releaseStarted.current = true;
    setOptions({fade: !reducedMotion, duration: reducedMotion ? 0 : 160});
    hideNativeSplash();
  }, [reducedMotion]);
  const initialContentReady = useCallback(() => {
    release();
    setContentReady(true);
  }, [release]);
  const value = useMemo(
    () => ({
      sessionReady,
      readyForPrompts: contentReady && sessionReady,
      initialContentReady,
      showLoadingHome: release,
      presentationSession,
    }),
    [
      initialContentReady,
      presentationSession,
      sessionReady,
      contentReady,
      release,
    ],
  );
  return (
    <StartupContext.Provider value={value}>{children}</StartupContext.Provider>
  );
};
