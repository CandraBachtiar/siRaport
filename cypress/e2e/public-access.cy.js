describe('Public and unauthenticated browser access', () => {
    it('renders the login page', () => {
        cy.visit('/login');
        cy.contains('h2', 'Masuk ke RaporKu').should('be.visible');
        cy.get('#email').should('be.visible');
        cy.get('#password').should('be.visible');
        cy.screenshot('login-page');
    });

    it('rejects invalid credentials with the application validation message', () => {
        cy.visit('/login');
        cy.get('#email').type('invalid-browser-test@raporku.test');
        cy.get('#password').type('invalid-password', { log: false });
        cy.contains('button[type="submit"]', 'Masuk').click();
        cy.get('[role="alert"]').should('contain.text', 'Email atau password tidak sesuai.');
        cy.location('pathname').should('eq', '/login');
    });

    it('redirects guests from protected dashboards to login', () => {
        cy.visit('/admin/dashboard');
        cy.location('pathname').should('eq', '/login');

        cy.visit('/guru/analisis-nilai');
        cy.location('pathname').should('eq', '/login');
    });
});
