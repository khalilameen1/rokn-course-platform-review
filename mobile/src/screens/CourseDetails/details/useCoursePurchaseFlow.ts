import {useCallback, useReducer} from 'react';
export type DialogStep = 'plans' | 'success' | null;

export type PurchaseFlowState = {
  step: DialogStep;
  selectedPlanCode: string;
  restoredPlanKey: string;
};

export type PurchaseFlowAction =
  | {type: 'reset'}
  | {type: 'ensure_plan'; planCode: string}
  | {type: 'restore_plan'; planCode: string; restoreKey: string}
  | {type: 'select_plan'; planCode: string}
  | {type: 'show'; step: Exclude<DialogStep, null>}
  | {type: 'close'};

export const initialCoursePurchaseFlowState: PurchaseFlowState = {
  step: null,
  selectedPlanCode: '',
  restoredPlanKey: '',
};

export const coursePurchaseFlowReducer = (
  state: PurchaseFlowState,
  action: PurchaseFlowAction,
): PurchaseFlowState => {
  switch (action.type) {
    case 'reset':
      return initialCoursePurchaseFlowState;
    case 'ensure_plan':
      return state.selectedPlanCode === action.planCode
        ? state
        : {...state, selectedPlanCode: action.planCode};
    case 'restore_plan':
      return {
        ...state,
        selectedPlanCode: action.planCode,
        restoredPlanKey: action.restoreKey,
      };
    case 'select_plan':
      return {
        ...state,
        selectedPlanCode: action.planCode,
        step: 'plans',
      };
    case 'show':
      return state.step === action.step ? state : {...state, step: action.step};
    case 'close':
      return state.step === null ? state : {...state, step: null};
  }
};

export function useCoursePurchaseFlow() {
  const [state, dispatch] = useReducer(
    coursePurchaseFlowReducer,
    initialCoursePurchaseFlowState,
  );

  const reset = useCallback(() => dispatch({type: 'reset'}), []);
  const ensurePlan = useCallback(
    (planCode: string) => dispatch({type: 'ensure_plan', planCode}),
    [],
  );
  const restorePlan = useCallback((planCode: string, restoreKey: string) => {
    dispatch({type: 'restore_plan', planCode, restoreKey});
  }, []);
  const selectPlan = useCallback(
    (planCode: string) => dispatch({type: 'select_plan', planCode}),
    [],
  );
  const showPlans = useCallback(
    () => dispatch({type: 'show', step: 'plans'}),
    [],
  );
  const showSuccess = useCallback(
    () => dispatch({type: 'show', step: 'success'}),
    [],
  );
  const close = useCallback(() => dispatch({type: 'close'}), []);

  return {
    close,
    ensurePlan,
    reset,
    restorePlan,
    selectPlan,
    selectedPlanCode: state.selectedPlanCode,
    showPlans,
    showSuccess,
    step: state.step,
    restoredPlanKey: state.restoredPlanKey,
  };
}
