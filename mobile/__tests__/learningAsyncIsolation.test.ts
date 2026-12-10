import fs from 'node:fs';
import path from 'node:path';

const source = (relativePath: string) =>
  fs.readFileSync(path.resolve(__dirname, '..', relativePath), 'utf8');

describe('learning async ownership contracts', () => {
  it('does not let a previous project operation update the active project', () => {
    const project = source(
      'src/components/VideoPlayer/projectTransition/useProjectSubmission.ts',
    );
    expect(project).toContain('generation: identityRef.current.generation + 1');
    expect(project).toContain('if (!ownsProject(id, generation)) return;');
    expect(project).toContain('setSending(false)');
  });

  it('does not restart a new reel when an old source refresh settles', () => {
    const player = source(
      'src/components/VideoPlayer/video/useVideoController.tsx',
    );
    const recovery = source(
      'src/components/VideoPlayer/video/usePlaybackRecovery.ts',
    );
    expect(player).toContain('playbackLifecycleGenerationRef.current += 1');
    expect(recovery).toContain('reelIdentity.current !== reelId');
    expect(recovery).toContain('generation !== lifecycleGeneration.current');
    expect(player).toContain('clearTimeout(longBufferTimerRef.current)');
    expect(player).toContain('clearTimeout(recoveryTimerRef.current)');
  });

  it('isolates upgrade and notification flights across accounts', () => {
    const chat = source(
      'src/components/VideoPlayer/courseChat/useCourseChatTurn.ts',
    );
    const chatUpgrade = source(
      'src/components/VideoPlayer/courseChat/useCourseChatUpgrade.ts',
    );
    const notifications = source(
      'src/screens/notifications/useNotificationsInbox.ts',
    );
    const upgradeOffer = source('src/hooks/useCourseUpgradeOffer.ts');
    expect(upgradeOffer).toContain('ownerRef.current === owner');
    expect(upgradeOffer).toContain('!cancelled');
    expect(chatUpgrade).toContain(
      'ownerKey: JSON.stringify([scope, serverBlockCode])',
    );
    expect(chatUpgrade).toContain('chatEntitlementRevision');
    expect(chat).toMatch(
      /sendGenerationRef\.current \+= 1;[\s\S]*setSending\(false\);[\s\S]*await cancelCourseAssistantTurn/,
    );
    const stopBlock = chat.slice(
      chat.indexOf('const stop = useCallback'),
      chat.indexOf('runTurnRef.current = runTurn'),
    );
    expect(stopBlock).toContain('generation: conversationGeneration.current');
    expect(stopBlock).toMatch(
      /const ownsStop = \(\) =>\s*noticeMountedRef\.current &&\s*stopFlightRef\.current === stopFlight &&\s*stopFlight\.generation === conversationGeneration\.current &&\s*activeConversation\.current === conversationScope/,
    );
    expect(stopBlock).toMatch(
      /await cancelCourseAssistantTurn\([\s\S]*?assertAccountSessionBoundary\(boundary\);\s*if \(!ownsStop\(\)\) return;/,
    );
    expect(stopBlock).toContain(
      'if (cancelledAtServer && sendFlightRef.current === stoppedSendFlight)',
    );
    expect(stopBlock).toContain(
      'resumeInterruptedTurnRef.current = !cancelledAtServer',
    );
    expect(chat).toContain('setRecoverySignal(value => value + 1)');
    // courseChatPolling verifies that status checks keep the same turn ID.
    expect(chat).toContain('sendGeneration === sendGenerationRef.current');
    expect(chat).toContain('if (!ownsTurn()) return;');
    expect(chat).toContain(
      '? await pollCourseAssistantTurn(retryClientRequestId)',
    );
    expect(chat).toContain(
      'courseChatFailureCanStartFreshTurn(response.canRetry)',
    );
    // Native picker ownership is covered by the real-hook behavioral cases in
    // courseChatPickerOwnership rather than matching implementation variable names.
    expect(notifications).toContain('new Map<string, symbol>()');
    expect(notifications).toContain(
      'readFlightsRef.current.get(item.id) === flight',
    );
  });

  // Checkout account and screen ownership are exercised in
  // courseSubscriptionCheckout.test.tsx, including return-storage waits.

  // Project submission, playback evidence and section completion ownership
  // are exercised through their durable outbox adapters instead of source
  // text: projectSubmissionOutboxOwnership, playbackEvidenceStorageOrdering,
  // sectionCompletionOwnership and sectionCompletionAcknowledgement.

  // The chat deadline and report polling cadence are exercised by
  // courseChatPolling, projectReportPolling and projectReportRetryOrdering.

  // Device list and revoke ownership are exercised through the rendered screen
  // in deviceSessionsAccountSwitch.test.tsx, including late reads and writes.
});
