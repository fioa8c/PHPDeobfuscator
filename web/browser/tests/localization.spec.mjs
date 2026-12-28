import { expect, test } from '@playwright/test';

test('switches an open report to Portuguese and remembers the language on reload', async ({ page }) => {
    await page.goto('/');
    const language = page.locator('#language');
    const status = page.getByRole('status');
    const decodedCode = page.locator('#decoded-code');
    const alert = page.locator('#alerts details').first();

    await expect(language).toHaveValue('en');
    await page.getByRole('button', { name: 'Load example' }).click();
    await page.getByRole('button', { name: 'Analyze code' }).click();
    await expect(status).toHaveText('Analysis complete.', { timeout: 20_000 });
    await expect(decodedCode).toContainText('review.txt');
    const decoded = await decodedCode.textContent();

    await alert.locator('summary').click();
    await expect(alert).toHaveJSProperty('open', true);
    await expect(alert.locator('summary')).toContainText('File modification');
    await expect(alert.getByRole('button', { name: /line/ }).first()).toBeVisible();

    await language.selectOption('pt-BR');
    await expect(status).toHaveText('Análise concluída.');
    await expect(alert).toHaveJSProperty('open', true);
    await expect(alert.locator('summary')).toContainText('Alteração de arquivo');
    await expect(alert.getByRole('button', { name: /linha/ }).first()).toBeVisible();
    await expect(decodedCode).toHaveText(decoded);

    await page.reload();
    await expect(language).toBeVisible();
    await expect(language).toHaveValue('pt-BR');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Análise de PHP');
});
