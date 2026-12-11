import React from 'react';
import {Alert} from 'react-native';
import {useMutation, useQuery, useQueryClient} from '@tanstack/react-query';
import {SettingRow} from '../../components/settings/SettingRow';
import {publicRequest} from '../../constants/api';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../services/query/accountQueryScope';
import {assertAccountSessionBoundary} from '../../services/accountStorage';
import {isApiRecord, payload} from '../../services/api/responseDecoding';

export const WhatsAppPreference = ({identityKey}: {identityKey: string}) => {
  const client = useQueryClient();
  const {scope} = useAccountQueryScope(identityKey);
  const key = [scope, 'settings-whatsapp'] as const;
  const connection = useQuery({
    queryKey: key,
    enabled: scope !== null,
    queryFn: async () => {
      const boundary = await captureScopedBoundary(scope!);
      const data = payload(await publicRequest.get('whatsapp-connection'));
      assertAccountSessionBoundary(boundary);
      return isApiRecord(data) && data.connected === true
        ? {
            phone: String(data.phone),
            optIn: data.marketing_opt_in === true,
            boundary,
          }
        : null;
    },
    gcTime: 0,
  });
  const update = useMutation({
    mutationFn: async (optIn: boolean) => {
      const current = connection.data;
      if (!current) return;
      assertAccountSessionBoundary(current.boundary);
      const result = payload(
        await publicRequest.put('whatsapp-connection/consent', {
          marketing_opt_in: optIn,
        }),
      );
      assertAccountSessionBoundary(current.boundary);
      if (
        !isApiRecord(result.connection) ||
        result.connection.marketing_opt_in !== optIn
      )
        throw new Error('WHATSAPP_CONSENT');
      client.setQueryData(key, {...current, optIn});
    },
    onError: () => Alert.alert('تعذّر تحديث تفضيلات واتساب'),
  });
  if (!connection.data) return null;
  return (
    <SettingRow
      title="رسائل ركن التسويقية على واتساب"
      subtitle={connection.data.phone}
      showChevron={false}
      toggle={{
        value: connection.data.optIn,
        onChange: value => {
          if (!update.isPending) update.mutate(value);
        },
      }}
    />
  );
};
