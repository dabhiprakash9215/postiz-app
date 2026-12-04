import { configureStore, createListenerMiddleware } from '@reduxjs/toolkit';
import dashboardUi, { savePreference, toggleChannelSidebar, toggleTheme } from './dashboardUiSlice';

const preferences = createListenerMiddleware();

export const store = configureStore({
  reducer: { dashboardUi },
  middleware: (getDefaultMiddleware) => getDefaultMiddleware().prepend(preferences.middleware),
  devTools: import.meta.env.DEV,
});

export type RootState = ReturnType<typeof store.getState>;
export type AppDispatch = typeof store.dispatch;

const startListening = preferences.startListening.withTypes<RootState, AppDispatch>();
startListening({
  actionCreator: toggleTheme,
  effect: (_, { getState }) => savePreference('mode', getState().dashboardUi.theme),
});
startListening({
  actionCreator: toggleChannelSidebar,
  effect: (_, { getState }) => savePreference('collapseMenu', getState().dashboardUi.channelSidebarCollapsed ? '1' : '0'),
});
