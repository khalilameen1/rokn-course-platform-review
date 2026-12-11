import React, {useEffect} from 'react';
import './src/localization/i18n.config';
import AppInitializer from './src/screens/AppInitializer';
import {AttachmentDownloadNoticeHost} from './src/components/VideoPlayer/AttachmentDownloadNoticeHost';
import {bootstrapOperationalDiagnostics} from './src/services/operationalTelemetry';
import {bootstrapProductFeatures} from './src/services/productFeatures';
import {AppArtworkProvider} from './src/components/AppArtworkProvider';

const App = () => {
  useEffect(() => {
    void bootstrapOperationalDiagnostics().catch(() => undefined);
    void bootstrapProductFeatures().catch(() => undefined);
  }, []);
  return (
    <AppArtworkProvider>
      <AppInitializer />
      <AttachmentDownloadNoticeHost />
    </AppArtworkProvider>
  );
};
export default App;
