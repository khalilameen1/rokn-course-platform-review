import fs from 'fs';
import path from 'path';

const source = (relativePath: string) =>
  fs.readFileSync(path.resolve(__dirname, '..', relativePath), 'utf8');

describe('course gate contracts', () => {
  it('keeps purchase and progression lock reasons in the API contract', () => {
    const baseResource = source(
      '../backend/app/Http/Resources/BaseCourseResource.php',
    );
    const learningResource = source(
      '../backend/app/Http/Resources/CourseResource.php',
    );
    const mapping = source(
      'src/components/VideoPlayer/courseLearning/mapping.ts',
    );

    expect(baseResource).toContain(
      "'lock_reason' => $isPreview ? null : 'course_purchase_required'",
    );
    expect(baseResource).not.toContain(
      "'sections' => $this->whenLoaded('sections'",
    );
    expect(learningResource).not.toContain("$baseData['sections'] =");
    expect(learningResource).toContain("['lock_reason'] ?? null");
    expect(mapping).toContain('valueAsString(section.lock_reason)');
  });

  it('does not render a public payload as an enrolled project-gated course', () => {
    const loader = source('src/screens/reels/useReelsCourseLoader.ts');
    expect(loader).toContain("accessType === 'none'");
    expect(loader).toContain("navigation.replace('CourseDetails'");
    expect(loader).toContain('const requestedAnchor = reloadTarget');
    expect(loader).toContain('reelId: params.reelId');
    expect(loader).toContain('lessonId: params.lessonId');
    expect(loader).toContain('projectId: params.projectId');
    expect(loader).toContain('resolveReelsFeedAnchor(');
  });

  it('keeps project portfolio publication explicit and entitlement gated', () => {
    // The backend rules (a portfolio item starts unpublished, finalize needs
    // uploaded media, entitlement is checked) are proven by backend HTTP
    // tests: PortfolioEndpointTest and PortfolioPublicationTest.
    const portfolioState = source('src/screens/Profile/portfolioState.ts');
    expect(portfolioState).toContain(
      'const hasUploadedWork = portfolioMediaCount(item) > 0',
    );
  });

  it('renders one entitlement-derived course CTA instead of a duplicate sticky action', () => {
    const screen = source('src/screens/CourseDetails/index.tsx');
    // Locked outline rows reuse the existing purchase route intent.
    expect(screen).toContain('onLockedSelect={openPaywallForLockedItem}');
    expect(screen).toContain('primaryActionLabel={primaryActionLabel}');
    expect(screen).not.toContain('<StickyCourseAction');
    expect(screen).not.toContain('useStickyCourseAction');
    expect(screen).not.toContain('<CourseCodeRedemptionDialog');

    const dialogs = source(
      'src/screens/CourseDetails/details/PurchaseDialogs.tsx',
    );
    const codeEntry = source(
      'src/screens/CourseDetails/details/CourseCodeEntry.tsx',
    );
    expect(dialogs).not.toContain('CourseCodeRedemptionDialog');
    expect(dialogs).toContain('<CourseSubscriptionSheet');
    expect(dialogs).not.toContain("dialogStep === 'topup'");
    expect(codeEntry).toContain('export function CourseCodeEntry');
    expect(dialogs).toContain('<CourseCodeEntry');
    expect(dialogs).not.toContain('CouponEntry');
  });

  it('cleans the matching accepted editor draft but preserves a new draft when recovering a previous pass', () => {
    const submission = source(
      'src/components/VideoPlayer/projectTransition/useProjectSubmission.ts',
    );
    const acceptedCleanup = submission.match(
      /if \(outcome\.accepted && !outcome\.preserveDraft\) \{([\s\S]*?)\n {8}\}/,
    )?.[1];

    // The rendered hook cases in projectSubmissionHydration exercise both
    // outcomes. This source contract also keeps their destructive cleanup
    // inside the ownership guard rather than merely checking a flag exists.
    expect(acceptedCleanup).toBeDefined();
    expect(acceptedCleanup).toContain(
      'draftSession.consume(outcome.submissionStatus, files)',
    );
    const editor = source(
      'src/components/VideoPlayer/projectTransition/useProjectDraftEditor.ts',
    );
    expect(editor).toContain('setFiles([])');
    expect(editor).toContain("setNote('')");
    expect(submission.match(/draftSession\.consume\(/g)).toHaveLength(1);
    expect(editor).toMatch(
      /clearProjectSubmissionDraft\(\s*projectId,\s*submittedFiles,\s*boundary,/,
    );
    // Recovering a previous pass with preserveDraft is exercised through the
    // submission outbox in projectSubmissionOutboxOwnership ("adopts a
    // previous pass without uploading or claiming the edited draft").
    expect(submission).not.toContain(
      'clearProjectSubmissionDraft(project.id, [], boundary)',
    );
  });
});
