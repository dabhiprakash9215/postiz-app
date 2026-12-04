import { configureStore, createListenerMiddleware } from '@reduxjs/toolkit';
import billing from './billingSlice';
import ui, { saveTheme, toggleTheme } from './uiSlice';

const preferences = createListenerMiddleware();

export const store = configureStore({
  reducer: { ui, billing },
  middleware: (getDefaultMiddleware) => getDefaultMiddleware().prepend(preferences.middleware),
  devTools: import.meta.env.DEV,
});

export type RootState = ReturnType<typeof store.getState>;
export type AppDispatch = typeof store.dispatch;

const startListening = preferences.startListening.withTypes<RootState, AppDispatch>();
startListening({
  actionCreator: toggleTheme,
  effect: (_, { getState }) => saveTheme(getState().ui.theme),
});
