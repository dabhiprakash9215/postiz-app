import { createSlice } from '@reduxjs/toolkit';
import type { PayloadAction } from '@reduxjs/toolkit';

export type BillingFilters = {
  from: string; to: string; dateBy: string; mode: string; status: string; workspace: string; customer: string; q: string;
  event: string; source: string; email: string; sort: string;
};

type BillingView = 'orders' | 'activity';

interface BillingState {
  filters: BillingFilters;
  view: BillingView;
  page: number;
  activePayment: string | null;
}

export function billingPeriod(days: number) {
  const today = new Intl.DateTimeFormat('sv-SE', { dateStyle: 'short', timeZone: 'Asia/Kolkata' }).format(new Date());
  const from = new Date(today + 'T00:00:00Z');
  from.setUTCDate(from.getUTCDate() - days + 1);
  return { from: from.toISOString().slice(0, 10), to: today };
}

export function defaultBillingFilters(): BillingFilters {
  return {
    ...billingPeriod(30), dateBy: 'created', mode: 'live', status: '', workspace: '', customer: '', q: '',
    event: '', source: '', email: '', sort: 'newest',
  };
}

function initialBillingState(): BillingState {
  return { filters: defaultBillingFilters(), view: 'orders', page: 1, activePayment: null };
}

const billing = createSlice({
  name: 'adminBilling',
  initialState: initialBillingState(),
  reducers: {
    applyBillingFilters(state, action: PayloadAction<{ filters: BillingFilters; view?: BillingView }>) {
      state.filters = action.payload.filters;
      state.view = action.payload.view ?? state.view;
      state.page = 1;
      state.activePayment = null;
    },
    setBillingView(state, action: PayloadAction<BillingView>) {
      state.view = action.payload;
      state.page = 1;
      state.activePayment = null;
    },
    setBillingPage(state, action: PayloadAction<number>) {
      state.page = action.payload;
      state.activePayment = null;
    },
    toggleBillingOrder(state, action: PayloadAction<string>) {
      state.activePayment = state.activePayment === action.payload ? null : action.payload;
    },
    resetBillingView: {
      reducer: (_state, action: PayloadAction<BillingState>) => action.payload,
      prepare: () => ({ payload: initialBillingState() }),
    },
  },
});

export const { applyBillingFilters, setBillingView, setBillingPage, toggleBillingOrder, resetBillingView } = billing.actions;
export default billing.reducer;
