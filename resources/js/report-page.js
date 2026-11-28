import { registerSubmitLock } from './ui-helpers';

export function initReportPage(root = document) {
    const getById = (id) => (root.getElementById ? root.getElementById(id) : root.querySelector(`#${id}`));

    const fertForm = getById('refreshFertilizerForm');
    const fertBtn = getById('recalculateFertilizerBtn');
    if (fertForm && fertBtn && fertForm.dataset.reportBound !== '1') {
        fertForm.dataset.reportBound = '1';
        registerSubmitLock(fertForm, fertBtn, 'Recalculating...');
    }

    const cropForm = getById('refreshCropForm');
    const cropBtn = getById('recalculateCropBtn');
    if (cropForm && cropBtn && cropForm.dataset.reportBound !== '1') {
        cropForm.dataset.reportBound = '1';
        registerSubmitLock(cropForm, cropBtn, 'Recalculating...');
    }

    const printBtn = getById('printReportBtn');
    if (printBtn && printBtn.dataset.printBound !== '1') {
        printBtn.dataset.printBound = '1';
        printBtn.addEventListener('click', () => {
            window.print();
        });
    }
}
