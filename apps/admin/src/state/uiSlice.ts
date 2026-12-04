import { createSlice } from '@reduxjs/toolkit';

const themeKey = 'socialite-theme';
type Theme = 'light' | 'dark';

function readTheme(): Theme {
  try {
    return localStorage.getItem(themeKey) === 'dark' ? 'dark' : 'light';
  } catch {
    return 'light';
  }
}

export function saveTheme(theme: Theme) {
  try {
    localStorage.setItem(themeKey, theme);
  } catch {
    // The theme still applies when browser storage is unavailable.
  }
}

const ui = createSlice({
  name: 'adminUi',
  initialState: { theme: readTheme(), navigationOpen: false },
  reducers: {
    toggleTheme(state) {
      state.theme = state.theme === 'dark' ? 'light' : 'dark';
    },
    toggleNavigation(state) {
      state.navigationOpen = !state.navigationOpen;
    },
    closeNavigation(state) {
      state.navigationOpen = false;
    },
  },
});

export const { toggleTheme, toggleNavigation, closeNavigation } = ui.actions;
export default ui.reducer;
