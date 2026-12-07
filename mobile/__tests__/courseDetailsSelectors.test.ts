import {selectCourseDetailsPresentation} from '../src/screens/CourseDetails/details/selectors';
import type {CourseAccessPlan, CourseDetails} from '../src/services/roknApi';

const plan = (code: string, priceEgp: number): CourseAccessPlan => ({
  code,
  name: code,
  priceEgp,
  chatEnabled: code !== 'basic',
  chatMessageLimit: code === 'mentor' ? 80 : 0,
  projectFeedbackLevel: code === 'mentor' ? 'enhanced' : 'pass_only',
  projectReportEnabled: code === 'mentor',
  projectOutputEnabled: code === 'mentor',
  certificateEnabled: true,
});

const course: CourseDetails = {
  id: '42',
  publishedRevision: 1,
  title: 'كورس الإنتاج',
  description: 'وصف الكورس',
  price: 300,
  instructor: 'مدرب ركن',
  instructorBio: '',
  owned: false,
  started: false,
  modules: [],
  reelCount: 18,
  projectCount: 2,
  previewReelCount: 3,
  ratingAverage: 4.8,
  ratingsCount: 91,
  userRating: null,
  studentsCount: 640,
  durationMinutes: 125,
  accessPlans: [plan('basic', 300), plan('mentor', 700)],
};

const presentation = (
  overrides: Partial<
    Parameters<typeof selectCourseDetailsPresentation>[0]
  > = {},
) =>
  selectCourseDetailsPresentation({
    remoteCourse: course,
    remoteError: '',
    remoteLoading: false,
    remoteSession: true,
    selectedPlanCode: 'mentor',
    ...overrides,
  });

describe('course details presentation contract', () => {
  it('keeps a coin-only cached offer unavailable for sale', () => {
    const result = presentation({
      remoteCourse: {...course, accessPlans: [{...plan('basic', 79), priceEgp: undefined}]},
    });
    expect(result.primaryAction.kind).toBe('price_unavailable');
  });

  it('preserves production metadata and the selected pricing tier', () => {
    const result = presentation();

    expect(result).toMatchObject({
      courseTitle: course.title,
      courseDescription: course.description,
      reelCount: 18,
      projectCount: 2,
      previewReelCount: 3,
      ratingAverage: 4.8,
      ratingsCount: 91,
      studentsCount: 640,
      durationMinutes: 125,
      coursePrice: 300,
      pageReady: true,
    });
    expect(result.selectedPlan?.code).toBe('mentor');
  });

  it('uses purchase as the primary entry and keeps the sample separate for a paid guest course', () => {
    const guestSample = presentation({remoteSession: false});
    expect(guestSample.primaryAction).toEqual({
      kind: 'login',
      label: 'اشترِ الآن',
    });
    expect(guestSample.showSecondaryPreview).toBe(true);
    expect(presentation({remoteSession: true}).showSecondaryPreview).toBe(true);
    expect(
      presentation({
        remoteCourse: {...course, previewReelCount: 0},
        remoteSession: false,
      }).primaryAction.kind,
    ).toBe('login');
    expect(
      presentation({
        remoteCourse: {...course, previewReelCount: 0},
        remoteSession: false,
      }).primaryActionLabel,
    ).toBe('اشترِ الآن');
    expect(
      presentation({
        remoteCourse: {...course, owned: true, started: true},
      }).primaryActionLabel,
    ).toBe('استكمل الكورس');
    expect(
      presentation({
        remoteCourse: {...course, owned: true, started: false},
      }).primaryAction,
    ).toEqual({kind: 'start', label: 'ابدأ الكورس'});
    expect(presentation().primaryAction).toEqual({
      kind: 'choose_plan',
      label: 'اشترِ الآن',
    });
  });

  it('buys a single paid tier but does not relabel an entirely free course as a purchase', () => {
    expect(
      presentation({
        remoteCourse: {...course, accessPlans: [plan('basic', 300)]},
      }).primaryAction,
    ).toEqual({kind: 'purchase', label: 'اشترِ الآن'});
    const freeCourse = {...course, price: 0, accessPlans: [plan('basic', 0)]};
    expect(presentation({remoteCourse: freeCourse}).primaryAction).toEqual({
      kind: 'free',
      label: 'ابدأ التعلّم مجانًا',
    });
    expect(
      presentation({remoteCourse: freeCourse, remoteSession: false})
        .primaryAction,
    ).toEqual({kind: 'preview', label: 'شاهد مجانًا'});
  });

  it('derives ownership only from the course entitlement snapshot', () => {
    expect(presentation({remoteCourse: {...course, owned: true}}).owned).toBe(
      true,
    );
    expect(presentation({remoteCourse: {...course, owned: false}}).owned).toBe(
      false,
    );
  });

  it('never exposes pricing tiers or educational access codes to a guest', () => {
    expect(presentation({remoteSession: false}).canChooseAccess).toBe(false);
    expect(presentation({remoteSession: null}).canChooseAccess).toBe(false);
    expect(presentation({remoteSession: true}).canChooseAccess).toBe(true);
    expect(
      presentation({remoteCourse: {...course, owned: true}}).canChooseAccess,
    ).toBe(false);
  });

  it('uses one decision for the CTA label and behavior when plans include a free tier', () => {
    const result = presentation({
      remoteCourse: {
        ...course,
        price: 0,
        accessPlans: [plan('basic', 0), plan('mentor', 700)],
      },
      selectedPlanCode: 'basic',
    });

    expect(result.primaryAction).toEqual({
      kind: 'choose_plan',
      label: 'اشترِ الآن',
    });
  });

  it('opens plan selection before optional wallet hints are available', () => {
    expect(presentation().primaryAction.kind).toBe('choose_plan');
  });

  it.each(['basic', 'mentor'])(
    'opens free and paid tier choices without waiting for wallet hints (selected=%s)',
    selectedPlanCode => {
      const input = {
        remoteCourse: {
          ...course,
          price: 0,
          accessPlans: [plan('basic', 0), plan('mentor', 700)],
        },
        selectedPlanCode,
      };
      expect(presentation(input).primaryAction.kind).toBe('choose_plan');
      expect(presentation(input).primaryAction.kind).toBe('choose_plan');
    },
  );

  it('does not require a wallet for an entirely free course', () => {
    expect(
      presentation({
        remoteCourse: {...course, price: 0, accessPlans: [plan('basic', 0)]},
        selectedPlanCode: 'basic',
      }).primaryAction.kind,
    ).toBe('free');
  });

  it('keeps both the definition and plan entry available while optional commerce hints load', () => {
    const result = presentation();

    expect(result.pageReady).toBe(true);
    expect(result.primaryAction).toEqual({
      kind: 'choose_plan',
      label: 'اشترِ الآن',
    });
    expect(result.primaryActionDisabled).toBe(false);
  });
});
