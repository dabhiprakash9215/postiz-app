import { createSlice } from '@reduxjs/toolkit';
import { getCookie, setCookie } from 'react-use-cookie';

type Theme = 'light' | 'dark';
type Preference = 'mode' | 'collapseMenu';

function readPreference(name: Preference): string {
  try {
    return getCookie(name);
  } catch {
    return '';
  }
}

export function savePreference(name: Preference, value: string) {
  try {
    setCookie(name, value);
  } catch {
    // Browser cookie restrictions should not prevent using the dashboard.
  }
}

const theme: Theme = readPreference('mode') === 'dark' ? 'dark' : 'light';

const dashboardUi = createSlice({
  name: 'dashboardUi',
  initialState: {
    theme,
    navigationOpen: false,
    channelSidebarCollapsed: readPreference('collapseMenu') === '1',
  },
  reducers: {
    toggleTheme(state) {
      state.theme = state.theme === 'dark' ? 'light' : 'dark';
    },
    openNavigation(state) {
      state.navigationOpen = true;
    },
    closeNavigation(state) {
      state.navigationOpen = false;
    },
    toggleChannelSidebar(state) {
      state.channelSidebarCollapsed = !state.channelSidebarCollapsed;
    },
  },
});

export const { toggleTheme, openNavigation, closeNavigation, toggleChannelSidebar } = dashboardUi.actions;
export default dashboardUi.reducer;
