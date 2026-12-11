import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {SettingRow} from '../src/components/settings/SettingRow';
import {WhatsAppPreference} from '../src/screens/settings/WhatsAppPreference';

const mockGet = jest.fn();
const mockPut = jest.fn();
jest.mock('../src/constants/api', () => ({
  publicRequest: {
    get: (...args: unknown[]) => mockGet(...args),
    put: (...args: unknown[]) => mockPut(...args),
  },
}));
jest.mock('../src/services/query/accountQueryScope', () => ({
  useAccountQueryScope: () => ({scope: 'user-123'}),
  captureScopedBoundary: async () => ({scope: 'user-123'}),
}));
jest.mock('../src/services/accountStorage', () => ({
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/components/settings/SettingRow', () => ({
  SettingRow: () => null,
}));

const response = (data: unknown) => ({data: {data}});

const openSettings = async () => {
  const client = new QueryClient({
    defaultOptions: {queries: {retry: false}, mutations: {gcTime: 0}},
  });
  let view!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    view = TestRenderer.create(
      <QueryClientProvider client={client}>
        <WhatsAppPreference identityKey="user-123" />
      </QueryClientProvider>,
    );
  });
  await act(async () => {
    await new Promise(resolve => setTimeout(resolve, 10));
  });
  return view;
};

it('lets a verified account withdraw consent and shows the saved selection', async () => {
  mockGet.mockResolvedValueOnce(
    response({connected: true, phone: '+20100000000', marketing_opt_in: true}),
  );
  mockPut.mockResolvedValueOnce(
    response({connection: {marketing_opt_in: false}}),
  );
  const view = await openSettings();
  const row = () => view.root.findByType(SettingRow).props;
  expect(row().subtitle).toBe('+20100000000');
  expect(row().toggle?.value).toBe(true);
  await act(async () => {
    row().toggle?.onChange(false);
  });
  await act(async () => {
    await new Promise(resolve => setTimeout(resolve, 10));
  });
  expect(mockPut).toHaveBeenCalledWith('whatsapp-connection/consent', {
    marketing_opt_in: false,
  });
  expect(row().toggle?.value).toBe(false);
  act(() => view.unmount());
});

it('hides the preference for an unlinked account', async () => {
  mockGet.mockResolvedValueOnce(response(null));
  const view = await openSettings();
  expect(view.root.findAllByType(SettingRow)).toHaveLength(0);
  act(() => view.unmount());
});
