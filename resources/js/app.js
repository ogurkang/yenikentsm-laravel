import 'admin-lte';
import { Modal } from 'bootstrap';

const themeSelect = document.querySelector('#market-theme');
const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
const themeKey = 'ysm-theme';
const companyCreateModal = document.querySelector('#company-create-modal');

if (companyCreateModal?.dataset.open === 'true') {
    new Modal(companyCreateModal).show();
}

function applyTheme(preference) {
    document.documentElement.dataset.bsTheme = preference === 'system'
        ? (systemTheme.matches ? 'dark' : 'light')
        : preference;
}

if (themeSelect) {
    const preferredTheme = localStorage.getItem(themeKey);
    themeSelect.value = ['system', 'light', 'dark'].includes(preferredTheme) ? preferredTheme : 'system';
    applyTheme(themeSelect.value);
    themeSelect.addEventListener('change', () => {
        localStorage.setItem(themeKey, themeSelect.value);
        applyTheme(themeSelect.value);
    });
    systemTheme.addEventListener('change', () => applyTheme(themeSelect.value));
}

const historyTable = document.querySelector('#company-history');
const customerTable = document.querySelector('#customer-table');
const reportChart = document.querySelector('#report-chart');

if (reportChart) {
    import('chart.js/auto').then(({ default: Chart }) => {
        const labels = JSON.parse(reportChart.dataset.labels || '[]');
        const values = JSON.parse(reportChart.dataset.values || '[]').map((value) => Number(value) / 100);
        new Chart(reportChart, {
            type: 'bar',
            data: { labels, datasets: [{ label: 'Satış (TL)', data: values, backgroundColor: '#087989' }] },
            options: { responsive: true, scales: { y: { beginAtZero: true } } },
        });
    });
}

const deliveryType = document.querySelector('#order-delivery-type');
if (deliveryType) {
    const addressField = document.querySelector('#order-address-field');
    const addressSelect = document.querySelector('#order-address');
    const updateAddressField = () => {
        const needsAddress = deliveryType.value === 'address';
        addressField.hidden = !needsAddress;
        addressSelect.disabled = !needsAddress;
        addressSelect.required = needsAddress;
    };
    deliveryType.addEventListener('change', updateAddressField);
    updateAddressField();
}

if (historyTable || customerTable) {
    import('./server-table.js').then(({ startServerTable }) => {
        if (historyTable) {
            startServerTable(historyTable, {
                fields: ['recorded_at', 'actor_name', 'previous_name', 'new_name'],
                emptyTable: 'Henüz ad değişikliği kaydı yok.',
                fallback: '#history-fallback',
            });
        }

        if (customerTable) {
            startServerTable(customerTable, {
                fields: ['name', 'type', 'phone', 'group_name', 'active', 'actions'],
                emptyTable: 'Henüz müşteri kaydı yok.',
                fallback: '#customers-fallback',
                actions: true,
                fixedPageLength: 10,
            });
        }
    });
}
