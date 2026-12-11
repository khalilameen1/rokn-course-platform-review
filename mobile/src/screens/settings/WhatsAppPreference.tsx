import React from 'react';
import {Alert} from 'react-native';
import {useMutation, useQuery, useQueryClient} from '@tanstack/react-query';
import {SettingRow} from '../../components/settings/SettingRow';
import {
  getWhatsAppPreference,
  updateWhatsAppPreference,
} from '../../services/api/accountProfile';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../services/query/accountQueryScope';
import {assertAccountSessionBoundary} from '../../services/accountStorage';

export const WhatsAppPreference = ({identityKey}: {identityKey: string}) => {
  const client = useQueryClient();
  const {scope} = useAccountQueryScope(identityKey);
  const key = [scope, 'settings-whatsapp'] as const;
  const connection = useQuery({
    queryKey: key,
    enabled: scope !== null,
    queryFn: async () => {
      const boundary = await captureScopedBoundary(scope!);
      const preference = await getWhatsAppPreference(boundary);
      return preference ? {...preference, boundary} : null;
    },
    gcTime: 0,
  });
  const update = useMutation({
    mutationFn: async (optIn: boolean) => {
      const current = connection.data;
      if (!current) return;
      await updateWhatsAppPreference(optIn, current.boundary);
      assertAccountSessionBoundary(current.boundary);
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
