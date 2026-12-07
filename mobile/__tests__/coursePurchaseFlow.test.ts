import {
  coursePurchaseFlowReducer,
  initialCoursePurchaseFlowState,
} from '../src/screens/CourseDetails/details/useCoursePurchaseFlow';

describe('course purchase flow', () => {
  it('keeps the selected tier in the purchase sheet', () => {
    const next = coursePurchaseFlowReducer(initialCoursePurchaseFlowState, {
      type: 'select_plan',
      planCode: 'guided',
    });
    expect(next).toEqual({
      restoredPlanKey: '',
      selectedPlanCode: 'guided',
      step: 'plans',
    });
  });

  it('restores a plan without pretending that checkout started', () => {
    expect(
      coursePurchaseFlowReducer(initialCoursePurchaseFlowState, {
        type: 'restore_plan',
        planCode: 'mentor',
        restoreKey: '52|mentor',
      }),
    ).toEqual({
      restoredPlanKey: '52|mentor',
      selectedPlanCode: 'mentor',
      step: null,
    });
  });

  it('closes and resets the whole purchase scope explicitly', () => {
    const success = {
      restoredPlanKey: '52|mentor',
      selectedPlanCode: 'mentor',
      step: 'success' as const,
    };
    expect(coursePurchaseFlowReducer(success, {type: 'close'}).step).toBeNull();
    expect(coursePurchaseFlowReducer(success, {type: 'reset'})).toBe(
      initialCoursePurchaseFlowState,
    );
  });
});
