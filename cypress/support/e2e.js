function signInAs(role) {
    cy.env([`${role}_EMAIL`, `${role}_PASSWORD`], { log: false }).then((credentials) => {
        const email = credentials[`${role}_EMAIL`];
        const password = credentials[`${role}_PASSWORD`];
        const dashboardByRole = {
            ADMIN: '/admin/dashboard',
            GURU: '/guru/dashboard',
            WALI: '/guru/wali-kelas/dashboard',
        };

        if (!email || !password) {
            throw new Error(`Missing local Cypress ${role} credentials.`);
        }

        const dashboard = dashboardByRole[role];
        if (!dashboard) {
            throw new Error(`Unsupported Cypress test role: ${role}.`);
        }

        cy.session([role, email], () => {
            cy.visit('/login');
            cy.get('#email').type(email, { log: false });
            cy.get('#password').type(password, { log: false });
            cy.contains('button[type="submit"]', 'Masuk').click();
            cy.location('pathname').should('eq', dashboard);
            cy.get('button[aria-label="Keluar dari akun"]').should('be.visible');
        }, {
            cacheAcrossSpecs: true,
            validate: () => {
                cy.request({ url: dashboard, followRedirect: false })
                    .its('status')
                    .should('eq', 200);
            },
        });
        cy.visit(dashboard);
    });
}

Cypress.Commands.add('signInAs', signInAs);
