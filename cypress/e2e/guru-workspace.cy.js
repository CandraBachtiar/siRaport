function selectMatchingOption(selector, predicate) {
    cy.get(`${selector} option`).then(($options) => {
        const option = [...$options].find((candidate) => predicate(candidate.textContent.trim()));
        expect(option, `matching option for ${selector}`).to.exist;
        cy.get(selector).select(option.value);
    });
}

function chooseMathClass(path) {
    cy.visit(path);
    selectMatchingOption('#tahun_ajaran_id', (text) => text.includes('2026/2027') && text.includes('Ganjil'));
    cy.get('#mata_pelajaran_id').should('not.be.disabled');
    selectMatchingOption('#mata_pelajaran_id', (text) => text.includes('Matematika V3F'));
    cy.get('#kelas_id').should('not.be.disabled');
    selectMatchingOption('#kelas_id', (text) => text.includes('V3F-A'));
}

function chooseSyntheticMathClass(path) {
    cy.visit(path);
    selectMatchingOption('#tahun_ajaran_id', (text) => text.includes('2026/2027') && text.includes('Ganjil'));
    cy.get('#mata_pelajaran_id').should('not.be.disabled');
    selectMatchingOption('#mata_pelajaran_id', (text) => text.includes('Matematika V3F'));
    cy.get('#kelas_id').should('not.be.disabled');
    selectMatchingOption('#kelas_id', (text) => text.includes('V3F-TEST-GANJIL-B'));
}

describe('Guru workspace browser workflows', () => {
    let scoreCleanup = null;

    beforeEach(() => {
        scoreCleanup = null;
        cy.signInAs('GURU');
        cy.location('pathname').should('eq', '/guru/dashboard');
    });

    afterEach(() => {
        if (!scoreCleanup) {
            return;
        }

        const { path, selector, originalValue } = scoreCleanup;
        cy.visit(path);
        cy.get(selector).invoke('val').then((currentValue) => {
            if (currentValue === originalValue) {
                return;
            }

            cy.get(selector).clear();
            if (originalValue !== '') {
                cy.get(selector).type(originalValue);
            }
            cy.contains('button', 'Simpan Nilai').click();
            cy.get(selector).should('have.value', originalValue);
        });
    });

    it('shows dashboard navigation and blocks admin-only pages', () => {
        cy.get('button[aria-label="Buka navigasi"]').click();
        cy.get('[data-dashboard-sidebar]').should('be.visible');
        cy.get('[data-dashboard-sidebar] nav a[href*="analisis-nilai"]').should('be.visible');
        cy.get('[data-dashboard-sidebar] nav a[href*="input-nilai"]').should('be.visible');
        cy.get('button[aria-label="Tutup navigasi"]').click();
        cy.visit('/admin/dashboard', { failOnStatusCode: false });
        cy.get('body').should('contain.text', '403');
    });

    it('filters input nilai and shows the synthetic student roster', () => {
        chooseSyntheticMathClass('/guru/input-nilai');
        cy.get('#penilaian_id').should('not.be.disabled');
        selectMatchingOption('#penilaian_id', (text) => text.includes('V3F Dropdown'));
        cy.contains('td', 'V3F-TEST-G1B Siswa 1').should('be.visible');
        cy.contains('td', 'V3F-TEST-G1B Siswa 2').should('be.visible');
        cy.get('[data-score-input]').should('have.length.at.least', 3);
        cy.screenshot('input-nilai-synthetic-roster');
    });

    it('rejects values below zero and above one hundred in the browser form', () => {
        chooseSyntheticMathClass('/guru/input-nilai');
        selectMatchingOption('#penilaian_id', (text) => text.includes('V3F Dropdown'));
        const input = () => cy.contains('td', 'V3F-TEST-G1B Siswa 1').closest('tr').find('input[data-score-input]');

        input().clear().type('-1');
        input().should(($field) => expect($field[0].validity.rangeUnderflow).to.eq(true));
        input().should('have.attr', 'min', '0');

        input().clear().type('101');
        input().should(($field) => expect($field[0].validity.rangeOverflow).to.eq(true));
        input().should('have.attr', 'max', '100');
    });

    it('saves a valid synthetic score and restores its original value after the test', () => {
        chooseSyntheticMathClass('/guru/input-nilai');
        selectMatchingOption('#penilaian_id', (text) => text.includes('V3F Dropdown'));
        cy.contains('td', 'V3F-TEST-G1B Siswa 1').closest('tr').find('input[data-score-input]').then(($input) => {
            const selector = `[data-score-input="${$input.attr('data-score-input')}"]`;
            const originalValue = $input.val() ?? '';
            cy.location().then((location) => {
                scoreCleanup = { path: `${location.pathname}${location.search}`, selector, originalValue };
            });

            cy.get(selector).clear().type('88');
            cy.contains('button', 'Simpan Nilai').click();
            cy.get(selector).should(($field) => expect(Number.parseFloat(String($field.val()))).to.eq(88));
            cy.contains('td', 'V3F-TEST-G1B Siswa 1').closest('tr').should('contain.text', 'Nilai tersimpan');
            cy.screenshot('input-nilai-save-success');
        });
    });

    it('shows class and individual analysis with the selected student context', () => {
        chooseMathClass('/guru/analisis-nilai');
        cy.contains('h3', 'Rata-rata Kelas per Penilaian').should('be.visible');
        cy.contains('h3', 'Distribusi nilai kelas').should('be.visible');
        cy.get('[data-chart-point]').should('have.length.at.least', 1);

        selectMatchingOption('#siswa_id', (text) => text.includes('V3F Siswa 1'));
        cy.contains('h3', 'Nilai Siswa per Penilaian').should('be.visible');
        cy.contains('h3', 'Distribusi nilai siswa').should('be.visible');
        cy.contains('h3', 'V3F Siswa 1').should('be.visible');

        selectMatchingOption('#siswa_id', (text) => text.includes('V3F Siswa 2'));
        cy.contains('h3', 'V3F Siswa 2').should('be.visible');

        selectMatchingOption('#siswa_id', (text) => text.includes('V3F Siswa 3'));
        cy.contains('h3', 'V3F Siswa 3').should('be.visible');
        cy.screenshot('analysis-individual-student');
    });

    it('returns from assessment detail to the same analysis filters', () => {
        chooseMathClass('/guru/analisis-nilai');
        cy.get('[data-chart-point]').should('have.length.at.least', 1);
        cy.contains('a', 'Lihat rincian & input').first().click();
        cy.location('pathname').should('include', '/guru/input-nilai');
        cy.get('[data-analysis-return-link]').should('be.visible').click();
        cy.location('pathname').should('eq', '/guru/analisis-nilai');
        cy.location('search').should('contain', 'tahun_ajaran_id=');
        cy.location('search').should('contain', 'mata_pelajaran_id=');
        cy.location('search').should('contain', 'kelas_id=');
        cy.contains('h3', 'Rata-rata Kelas per Penilaian').should('be.visible');
    });

    it('opens the selected teaching assignment rekap', () => {
        chooseMathClass('/guru/analisis-nilai');
        cy.contains('a', 'Lihat Rekap').click();
        cy.location('pathname').should('eq', '/guru/rekap-nilai');
        cy.contains('h1', 'Rekap Hasil per TP').should('be.visible');
        cy.contains('h2', 'Matematika V3F').should('be.visible');
    });
});
