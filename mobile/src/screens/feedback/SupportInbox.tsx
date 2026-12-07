import React, {useEffect, useState} from 'react';
import * as WebBrowser from 'expo-web-browser';
import {Container} from '../../components/containers/Containers';
import {StatusView} from '../../components/ui/PremiumUI';
import HeaderWithBack from '../../components/view/HeaderWithBack';
import {BrandColors} from '../../constants/brandTokens';
import {openSupportInbox} from '../../services/supportInbox';

export function SupportInbox() {
  const [state, setState] = useState<'opening' | 'opened' | 'failed'>('opening');
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setState('opening');
    const open = async () => {
      try {
        const url = await openSupportInbox(controller.signal);
        if (controller.signal.aborted) return;
        await WebBrowser.openBrowserAsync(url, {
          enableBarCollapsing: true,
          showTitle: false,
          toolbarColor: BrandColors.canvas,
          controlsColor: BrandColors.primaryText,
        });
        if (!controller.signal.aborted) setState('opened');
      } catch {
        if (!controller.signal.aborted) setState('failed');
      }
    };
    void open();
    return () => {
      controller.abort();
    };
  }, [attempt]);

  return (
    <Container noPadding>
      <HeaderWithBack title="تواصل معنا" />
      <StatusView
        state={state === 'opening' ? 'loading' : state === 'failed' ? 'error' : 'empty'}
        title={state === 'opening' ? 'جار فتح المحادثة' : state === 'failed' ? 'تعذّر فتح المحادثة' : 'محادثات الدعم'}
        actionLabel={state === 'opening' ? undefined : state === 'failed' ? 'إعادة المحاولة' : 'فتح المحادثة'}
        onAction={() => setAttempt(n => n + 1)}
      />
    </Container>
  );
}
