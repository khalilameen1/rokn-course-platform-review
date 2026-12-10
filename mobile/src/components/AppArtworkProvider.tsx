import React, {useEffect, useMemo} from 'react';
import {useAppForegroundState} from '../hooks/useAppActiveState';
import {
  getPublicAppSettings,
  usePublicAppSettingsSnapshot,
} from '../services/publicAppSettings';
import {ArtworkContext} from './ui/AppArtwork';

/** Network lifecycle belongs to the app root, not individual images. */
export const AppArtworkProvider = ({children}: React.PropsWithChildren) => {
  const active = useAppForegroundState();
  const settings = usePublicAppSettingsSnapshot();
  const urls = settings?.artwork;
  const defaults = settings?.artwork_defaults;
  const artwork = useMemo(() => ({urls: urls ?? {}, defaults}), [urls, defaults]);

  useEffect(() => {
    if (active) void getPublicAppSettings().catch(() => undefined);
  }, [active]);

  return (
    <ArtworkContext.Provider value={artwork}>
      {children}
    </ArtworkContext.Provider>
  );
};
