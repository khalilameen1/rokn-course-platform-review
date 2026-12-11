import React from 'react';
import {useIsFocused, useNavigation} from '@react-navigation/native';
import {useInfiniteQuery} from '@tanstack/react-query';
import {Pressable, Text} from 'react-native';
import {Container, Content} from '../../components/containers/Containers';
import {StatusView} from '../../components/ui/PremiumUI';
import HeaderWithBack from '../../components/view/HeaderWithBack';
import type {RootNavigation} from '../../navigation/types';
import {loadOpenSupportReports} from '../../services/productFeedback';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../services/query/accountQueryScope';
import {accountQueryKeys} from '../../services/query/queryKeys';
import {styles} from './styles';

export function OpenSupportReports({identity}: {identity: string}) {
  const navigation = useNavigation<RootNavigation>();
  const focused = useIsFocused();
  const {scope, failed, retry} = useAccountQueryScope(identity);
  const reports = useInfiniteQuery({
    queryKey: accountQueryKeys(scope).openSupportReports(),
    enabled: focused && scope !== null,
    initialPageParam: null as number | null,
    queryFn: async ({pageParam, signal}) => {
      if (scope === null) throw new Error('SUPPORT_REQUIRES_ACCOUNT');
      const owner = await captureScopedBoundary(scope);
      return loadOpenSupportReports(owner, pageParam, signal);
    },
    getNextPageParam: page => page.next,
  });
  const items = reports.data?.pages.flatMap(page => page.items) ?? [];

  return (
    <Container noPadding>
      <Content noPadding>
        <HeaderWithBack title="بلاغاتي المفتوحة" />
        {failed || (reports.isError && !reports.data) ? (
          <StatusView
            state="error"
            title="تعذّر تحميل البلاغات"
            actionLabel="إعادة المحاولة"
            onAction={failed ? retry : () => void reports.refetch()}
          />
        ) : reports.isPending ? (
          <StatusView state="loading" title="جارٍ تحميل البلاغات" />
        ) : items.length === 0 ? (
          <StatusView state="empty" title="مفيش بلاغات مفتوحة" />
        ) : (
          <>
            {items.map(item => (
              <Pressable
                key={item.publicId}
                accessibilityRole="button"
                style={styles.timelineMessage}
                onPress={() =>
                  navigation.push('Feedback', {caseId: item.publicId})
                }>
                <Text style={styles.timelineAuthor}>
                  بلاغ {item.caseNumber}
                </Text>
                <Text numberOfLines={2} style={styles.timelineText}>
                  {item.message}
                </Text>
              </Pressable>
            ))}
            {reports.hasNextPage && (
              <Pressable
                accessibilityRole="button"
                style={styles.caseHeaderAction}
                disabled={reports.isFetching}
                onPress={() =>
                  void reports.fetchNextPage({cancelRefetch: false})
                }>
                <Text style={styles.modeButtonText}>
                  {reports.isFetchingNextPage
                    ? 'جارٍ التحميل'
                    : reports.isFetchNextPageError
                    ? 'إعادة المحاولة'
                    : 'عرض المزيد'}
                </Text>
              </Pressable>
            )}
          </>
        )}
      </Content>
    </Container>
  );
}
