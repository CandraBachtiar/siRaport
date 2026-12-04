describe('Wali kelas report workspace', () => {
    beforeEach(() => {
        cy.signInAs('WALI');
    });

    it('opens report data and shows completeness and description status', () => {
        cy.visit('/guru/wali-kelas/rapor', { failOnStatusCode: false });
        cy.contains('h1', 'Data Rapor').should('be.visible');
        cy.contains('Status Nilai').should('be.visible');
        cy.contains('Status Deskripsi').should('be.visible');
        cy.contains('Status Rapor').should('be.visible');
        cy.screenshot('report-completeness');
    });

    it('opens a report preview and indicates whether printing is ready', () => {
        cy.visit('/guru/wali-kelas/rapor');
        cy.contains('a', 'Buka Rapor').first().click();
        cy.contains('p', 'Preview Rapor').should('be.visible');
        cy.get('body').should(($body) => {
            expect($body.text()).to.match(/Cetak Lengkap|Cetak Isi/);
        });
    });

    it('opens the description workspace and exposes the validation state', () => {
        cy.visit('/guru/wali-kelas/deskripsi-rapor');
        cy.contains('h1', 'Deskripsi Rapor').should('be.visible');
        cy.get('body').should(($body) => {
            expect($body.text()).to.match(/Tinjau Deskripsi|Pilih kelas dengan siswa/);
        });
    });

    it('denies report workspace to a guru who is not the active homeroom teacher', () => {
        cy.signInAs('GURU');
        cy.visit('/guru/wali-kelas/rapor', { failOnStatusCode: false });
        cy.get('body').should('contain.text', '403');
    });

    it('shows historical homeroom records without edit or print controls', () => {
        cy.visit('/guru/wali-kelas/riwayat-wali-kelas');
        cy.contains('h1', 'Riwayat Wali Kelas').should('be.visible');

        cy.get('body').then(($body) => {
            const historyLink = $body.find('a[href*="/guru/wali-kelas/riwayat-wali-kelas/"]').first();

            if (historyLink.length === 0) {
                expect($body.text()).to.match(/Belum ada riwayat|Belum tersedia/);
                return;
            }

            cy.wrap(historyLink).click();
            cy.get('body').should('not.contain.text', 'Cetak');
            cy.get('body').should('not.contain.text', 'Simpan');
        });
    });
});
