describe('Authentication and access routing', () => {
    it('routes the admin account to its dashboard and logs out', () => {
        cy.signInAs('ADMIN');
        cy.location('pathname').should('eq', '/admin/dashboard');
        cy.get('main h1').should('contain.text', 'Selamat datang');
        cy.screenshot('admin-dashboard');
        cy.get('button[aria-label="Keluar dari akun"]').should('be.visible').click();
        cy.location('pathname').should('eq', '/login');
    });

    it('routes the guru account to its dashboard and logs out', () => {
        cy.signInAs('GURU');
        cy.location('pathname').should('eq', '/guru/dashboard');
        cy.get('button[aria-label="Buka navigasi"]').click();
        cy.get('[data-dashboard-sidebar] nav').should('be.visible').and('contain.text', 'Input Nilai');
        cy.screenshot('guru-dashboard');
        cy.get('button[aria-label="Tutup navigasi"]').click();
        cy.get('button[aria-label="Keluar dari akun"]').should('be.visible').click();
        cy.location('pathname').should('eq', '/login');
    });
});
