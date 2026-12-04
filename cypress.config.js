import { defineConfig } from 'cypress';

export default defineConfig({
    e2e: {
        baseUrl: 'http://127.0.0.1:8001',
        specPattern: 'cypress/e2e/**/*.cy.js',
        supportFile: 'cypress/support/e2e.js',
        video: true,
        screenshotOnRunFailure: true,
        defaultCommandTimeout: 10000,
        pageLoadTimeout: 30000,
        setupNodeEvents(on, config) {
            for (const role of ['ADMIN', 'GURU', 'WALI']) {
                config.env[`${role}_EMAIL`] = process.env[`CYPRESS_${role}_EMAIL`];
                config.env[`${role}_PASSWORD`] = process.env[`CYPRESS_${role}_PASSWORD`];
            }

            return config;
        },
    },
});
