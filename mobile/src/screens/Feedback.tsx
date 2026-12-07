import React from 'react';
import {useIsFocused, useRoute} from '@react-navigation/native';
import {useSelector} from 'react-redux';
import {Container, Content} from '../components/containers/Containers';
import HeaderWithBack from '../components/view/HeaderWithBack';
import type {RootRoute} from '../navigation/types';
import {sessionIdentityKey} from '../services/accountStorage';
import type {RootState} from '../store/store';
import {FeedbackConversation} from './feedback/FeedbackConversation';
import {useFeedbackCases} from './feedback/useFeedbackCases';
import {SupportInbox} from './feedback/SupportInbox';

function ReportConversation({identity, id, refresh}: {identity: string; id: string; refresh?: number}) {
  const focused = useIsFocused();
  const cases = useFeedbackCases(identity, id, focused, refresh);
  return (
    <Container noPadding>
      <Content noPadding>
        <HeaderWithBack title="متابعة البلاغ" />
            <FeedbackConversation
              cases={cases.supportCases}
              casesBusy={cases.casesBusy}
              casesError={cases.casesError}
              onArtifactLoadError={cases.markArtifactLoadFailed}
              onChooseReplyAttachment={() => void cases.chooseReplyScreenshot()}
              onCloseArtifact={cases.closeArtifact}
              onOpenArtifact={(artifact, forceRefresh) =>
                void cases.openArtifact(artifact, forceRefresh)
              }
              onRefresh={() => void cases.reloadCases()}
              onRemoveReplyAttachment={cases.removeReplyScreenshot}
              onReplyChange={cases.setReply}
              onLoadMore={cases.loadMoreCases}
              onSelectCase={cases.selectCase}
              onSendReply={() => void cases.sendReply()}
              previewArtifact={cases.previewArtifact}
              previewLoadFailed={cases.previewLoadFailed}
              previewBusy={cases.previewBusy}
              previewRequestKey={cases.previewRequestKey}
              replyAttachment={cases.replyAttachment}
              replyAttachmentBusy={cases.replyAttachmentBusy}
              replyBusy={cases.replyBusy}
              replyError={cases.replyError}
              replyReady={cases.replyReady}
              replyRestoreError={cases.replyRestoreError}
              onRetryReplyRestore={cases.retryReplyRestore}
              replyMessage={cases.replyMessage}
              selectedCase={cases.selectedCase}
              selectedCaseId={cases.selectedCaseId}
            />
      </Content>
    </Container>
  );
}

export default function Feedback() {
  const route = useRoute<RootRoute<'Feedback'>>();
  const identity = useSelector((state: RootState) => sessionIdentityKey(state.auth.userData));
  const id = route.params?.caseId;
  return id
    ? <ReportConversation key={identity + id} identity={identity} id={id} refresh={route.params?.refreshSequence} />
    : <SupportInbox key={identity} />;
}
