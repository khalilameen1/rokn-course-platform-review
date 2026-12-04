import React from 'react';
import ReactTestRenderer from 'react-test-renderer';
import {
  FullNameIcon,
  MoreBellIcon,
  MoreDeleteAccountIcon,
  MoreEditAccountIcon,
  MoreInfoIcon,
  MoreLogoutIcon,
  MoreRateAppIcon,
  SettingsClearHistoryIcon,
  SettingsDevicesIcon,
  SettingsFeedbackIcon,
  SettingsHistoryIcon,
  SettingsMarketingIcon,
  SettingsPortfolioIcon,
  SettingsPrivacyIcon,
  SettingsQualityIcon,
  SettingsReminderIcon,
  SettingsTermsIcon,
} from '../src/assets/SVG';

const settingsIcons = {
  FullNameIcon,
  MoreBellIcon,
  MoreDeleteAccountIcon,
  MoreEditAccountIcon,
  MoreInfoIcon,
  MoreLogoutIcon,
  MoreRateAppIcon,
  SettingsClearHistoryIcon,
  SettingsDevicesIcon,
  SettingsFeedbackIcon,
  SettingsHistoryIcon,
  SettingsMarketingIcon,
  SettingsPortfolioIcon,
  SettingsPrivacyIcon,
  SettingsQualityIcon,
  SettingsReminderIcon,
  SettingsTermsIcon,
};

describe('settings icon language', () => {
  it('gives every setting action a distinct visual shape', async () => {
    const rendered = new Map<string, string>();

    for (const [name, Icon] of Object.entries(settingsIcons)) {
      let renderer: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(<Icon />);
      });
      rendered.set(name, JSON.stringify(renderer!.toJSON()));
      await ReactTestRenderer.act(() => {
        renderer!.unmount();
      });
    }

    expect(new Set(rendered.values()).size).toBe(rendered.size);
  });
});
