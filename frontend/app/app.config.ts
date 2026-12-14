export default defineAppConfig({
  ui: {
    colors: {
      primary: 'blue',
      warning: 'amber',
      neutral: 'zinc',
    },
    dashboardPanel: {
      slots: {
        // Page background behind the cards; cards and the navbar use bg-default.
        body: 'pb-20 bg-muted',
      },
    },
  },
})
