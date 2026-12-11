import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {openBrowserAsync} from 'expo-web-browser';
import {SupportInbox} from '../src/screens/feedback/SupportInbox';
import {openSupportInbox} from '../src/services/supportInbox';

jest.mock('../src/services/supportInbox', () => ({openSupportInbox: jest.fn()}));
jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({navigate: jest.fn()}),
}));
jest.mock('expo-web-browser', () => ({openBrowserAsync: jest.fn(async () => ({}))}));
jest.mock('../src/components/containers/Containers', () => ({Container: 'Container'}));
jest.mock('../src/components/ui/PremiumUI', () => ({StatusView: 'Status'}));
jest.mock('../src/components/view/HeaderWithBack', () => 'Header');

it('discards a late session after the learner changes accounts', async () => {
  let first!: (url: string) => void;
  const open = jest.mocked(openSupportInbox);
  open.mockImplementationOnce(() => new Promise(resolve => { first = resolve; }))
    .mockResolvedValueOnce('https://support.example.test/open/second');
  let view!: TestRenderer.ReactTestRenderer;
  await act(async () => { view = TestRenderer.create(<SupportInbox key="first" />); });
  const firstSignal = open.mock.calls[0][0];
  await act(async () => { view.update(<SupportInbox key="second" />); });
  await act(async () => { first('https://support.example.test/open/first'); });
  expect(firstSignal.aborted).toBe(true);
  expect(openBrowserAsync).toHaveBeenCalledTimes(1);
  expect(openBrowserAsync).toHaveBeenCalledWith('https://support.example.test/open/second', expect.anything());
  await act(async () => view.unmount());
});
