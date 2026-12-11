import React from 'react';
import {Image} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {ManagedArticle} from '../src/screens/Informations/ManagedArticle';
import {openExternalUrlOnce} from '../src/services/systemActions';

jest.mock('../src/services/systemActions', () => ({openExternalUrlOnce: jest.fn().mockResolvedValue(undefined)}));

it('renders the dashboard article and opens its published link', async () => {
  let view!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    view = TestRenderer.create(<ManagedArticle html={'<h2>العنوان</h2><ul><li>بند</li></ul><a href="https://rokn.app/contact">الدعم</a><img src="https://example.test/a.png">'} />);
  });
  try {
    const text = JSON.stringify(view.toJSON());
    expect(text).toContain('العنوان');
    expect(text).toContain('بند');
    const link = view.root.findAll(node => node.props.accessibilityRole === 'link' && typeof node.props.onPress === 'function')[0];
    expect(link).toBeDefined();
    await act(async () => link.props.onPress({persist: () => {}}));
    expect(openExternalUrlOnce).toHaveBeenCalledWith('https://rokn.app/contact');
    expect(view.root.findAllByType(Image)).toHaveLength(0);
  } finally {
    await act(async () => view.unmount());
  }
});
