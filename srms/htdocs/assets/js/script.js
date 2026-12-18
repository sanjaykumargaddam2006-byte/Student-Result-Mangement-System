// SRMS - Student Result Management System
// JavaScript Functions for Enhanced Interactivity

// Show alert message
function showAlert(type, message) {
    const alertDiv = document.createElement('div');
    alertDiv.className = `alert alert-${type}`;
    alertDiv.textContent = message;
    alertDiv.style.margin = '20px';
    alertDiv.style.position = 'fixed';
    alertDiv.style.top = '70px';
    alertDiv.style.right = '20px';
    alertDiv.style.zIndex = '1000';
    alertDiv.style.maxWidth = '400px';
    
    document.body.appendChild(alertDiv);
    
    setTimeout(() => {
        alertDiv.remove();
    }, 5000);
}

// Validate email
function validateEmail(email) {
    const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    return emailRegex.test(email);
}

// Validate phone number
function validatePhone(phone) {
    const phoneRegex = /^[0-9]{10}$/;
    return phoneRegex.test(phone);
}

// Format date
function formatDate(dateString) {
    const options = { year: 'numeric', month: 'long', day: 'numeric' };
    return new Date(dateString).toLocaleDateString('en-US', options);
}

// Calculate grade based on marks
function calculateGrade(marks) {
    if (marks >= 90) return 'A+';
    if (marks >= 80) return 'A';
    if (marks >= 70) return 'B+';
    if (marks >= 60) return 'B';
    if (marks >= 50) return 'C';
    return 'F';
}

// Print results
function printResults() {
    window.print();
}

// Download results as CSV
function downloadResultsCSV() {
    const table = document.querySelector('.table');
    if (!table) {
        showAlert('danger', 'No results table found');
        return;
    }

    let csv = 'Subject,Theory Marks,Practical Marks,Total Marks,Grade\n';
    const rows = table.querySelectorAll('tbody tr');
    
    rows.forEach(row => {
        const cells = row.querySelectorAll('td');
        if (cells.length >= 5) {
            csv += `"${cells[0].textContent}",${cells[1].textContent},${cells[2].textContent},${cells[3].textContent},"${cells[4].textContent}"\n`;
        }
    });

    const blob = new Blob([csv], { type: 'text/csv' });
    const url = window.URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'results.csv';
    a.click();
    window.URL.revokeObjectURL(url);
}

// Search table functionality
function searchTable(inputId, tableSelector) {
    const input = document.getElementById(inputId);
    if (!input) return;

    input.addEventListener('keyup', function() {
        const searchTerm = this.value.toLowerCase();
        const table = document.querySelector(tableSelector);
        if (!table) return;

        const rows = table.querySelectorAll('tbody tr');
        let visibleCount = 0;

        rows.forEach(row => {
            const text = row.textContent.toLowerCase();
            if (text.includes(searchTerm)) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });

        if (visibleCount === 0) {
            const noResultsRow = table.querySelector('.no-results');
            if (!noResultsRow) {
                const row = table.querySelector('tbody').insertRow();
                row.classList.add('no-results');
                row.innerHTML = '<td colspan="100%" style="text-align: center; padding: 40px; color: #7f8c8d;">No results found</td>';
            }
        } else {
            const noResultsRow = table.querySelector('.no-results');
            if (noResultsRow) {
                noResultsRow.remove();
            }
        }
    });
}

// Sort table by column
function sortTable(columnIndex, tableSelector) {
    const table = document.querySelector(tableSelector);
    if (!table) return;

    const rows = Array.from(table.querySelectorAll('tbody tr'));
    const isNumeric = !isNaN(rows[0].querySelectorAll('td')[columnIndex].textContent);
    
    rows.sort((a, b) => {
        const aValue = a.querySelectorAll('td')[columnIndex].textContent;
        const bValue = b.querySelectorAll('td')[columnIndex].textContent;

        if (isNumeric) {
            return parseFloat(aValue) - parseFloat(bValue);
        }
        return aValue.localeCompare(bValue);
    });

    const tbody = table.querySelector('tbody');
    rows.forEach(row => tbody.appendChild(row));
}

// Filter table by select dropdown
function filterTableBySelect(selectId, columnIndex, tableSelector) {
    const selectElement = document.getElementById(selectId);
    if (!selectElement) return;

    selectElement.addEventListener('change', function() {
        const filterValue = this.value.toLowerCase();
        const table = document.querySelector(tableSelector);
        if (!table) return;

        const rows = table.querySelectorAll('tbody tr');
        rows.forEach(row => {
            const cellValue = row.querySelectorAll('td')[columnIndex].textContent.toLowerCase();
            if (filterValue === '' || cellValue.includes(filterValue)) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    });
}

// Confirm delete action
function confirmDelete(message = 'Are you sure you want to delete this item?') {
    return confirm(message);
}

// Toggle visibility
function toggleElement(elementId) {
    const element = document.getElementById(elementId);
    if (element) {
        element.style.display = element.style.display === 'none' ? 'block' : 'none';
    }
}

// Calculate average from array of numbers
function calculateAverage(numbers) {
    if (numbers.length === 0) return 0;
    const sum = numbers.reduce((a, b) => a + b, 0);
    return (sum / numbers.length).toFixed(2);
}

// Validate form before submission
function validateForm(formId) {
    const form = document.getElementById(formId);
    if (!form) return false;

    const inputs = form.querySelectorAll('[required]');
    let isValid = true;

    inputs.forEach(input => {
        if (!input.value.trim()) {
            input.style.borderColor = 'var(--danger-color)';
            isValid = false;
        } else {
            input.style.borderColor = '';
        }

        if (input.type === 'email' && input.value && !validateEmail(input.value)) {
            input.style.borderColor = 'var(--danger-color)';
            isValid = false;
        }
    });

    return isValid;
}

// Auto-calculate total marks
function calculateTotalMarks(theoryInputId, practicalInputId, totalInputId) {
    const theoryInput = document.getElementById(theoryInputId);
    const practicalInput = document.getElementById(practicalInputId);
    const totalInput = document.getElementById(totalInputId);

    if (!theoryInput || !practicalInput || !totalInput) return;

    function updateTotal() {
        const theory = parseFloat(theoryInput.value) || 0;
        const practical = parseFloat(practicalInput.value) || 0;
        const total = theory + practical;
        totalInput.value = total.toFixed(2);
    }

    theoryInput.addEventListener('input', updateTotal);
    practicalInput.addEventListener('input', updateTotal);
}

// Disable form on submission
function disableFormOnSubmit(formId) {
    const form = document.getElementById(formId);
    if (form) {
        form.addEventListener('submit', function() {
            const buttons = this.querySelectorAll('button[type="submit"]');
            buttons.forEach(btn => {
                btn.disabled = true;
                btn.textContent = 'Processing...';
            });
        });
    }
}

// Clear form fields
function clearForm(formId) {
    const form = document.getElementById(formId);
    if (form) {
        form.reset();
    }
}

// Add loading spinner
function showLoader() {
    const loader = document.createElement('div');
    loader.id = 'loader';
    loader.style.cssText = `
        position: fixed;
        top: 50%;
        left: 50%;
        transform: translate(-50%, -50%);
        background: rgba(0,0,0,0.7);
        padding: 40px;
        border-radius: 8px;
        color: white;
        z-index: 2000;
        font-size: 1.2rem;
    `;
    loader.textContent = 'Loading...';
    document.body.appendChild(loader);
}

function hideLoader() {
    const loader = document.getElementById('loader');
    if (loader) {
        loader.remove();
    }
}

// Prevent double form submission
function preventDoubleSubmit(formId) {
    const form = document.getElementById(formId);
    if (form) {
        form.addEventListener('submit', function() {
            const submitBtn = this.querySelector('button[type="submit"]');
            if (submitBtn) {
                submitBtn.disabled = true;
                setTimeout(() => {
                    submitBtn.disabled = false;
                }, 3000);
            }
        });
    }
}

// Modal functionality
function openModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
        modal.style.display = 'block';
    }
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
        modal.style.display = 'none';
    }
}

// Close modal when clicking outside
document.addEventListener('DOMContentLoaded', function() {
    const modals = document.querySelectorAll('.modal');
    modals.forEach(modal => {
        window.addEventListener('click', function(event) {
            if (event.target === modal) {
                modal.style.display = 'none';
            }
        });
    });
});

// Format number with commas
function formatNumber(num) {
    return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

// Download table as PDF
function downloadTablePDF(tableId, filename = 'export.pdf') {
    const table = document.getElementById(tableId) || document.querySelector('.table');
    if (!table) {
        showAlert('danger', 'No table found for download');
        return;
    }

    let htmlContent = '<html><head>';
    htmlContent += '<meta charset="UTF-8">';
    htmlContent += '<title>' + filename + '</title>';
    htmlContent += '<style>';
    htmlContent += 'body { font-family: Arial, sans-serif; margin: 20px; }';
    htmlContent += 'table { width: 100%; border-collapse: collapse; }';
    htmlContent += 'th { background-color: #2c3e50; color: white; padding: 10px; text-align: left; }';
    htmlContent += 'td { padding: 8px; border-bottom: 1px solid #ddd; }';
    htmlContent += 'tr:nth-child(even) { background-color: #f9f9f9; }';
    htmlContent += '</style></head><body>';
    htmlContent += table.outerHTML;
    htmlContent += '</body></html>';

    const blob = new Blob([htmlContent], { type: 'text/html' });
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename + '.html';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    window.URL.revokeObjectURL(url);
}

// Download table as CSV
function downloadTableCSV(tableId, filename = 'export.csv') {
    const table = document.getElementById(tableId) || document.querySelector('.table');
    if (!table) {
        showAlert('danger', 'No table found for download');
        return;
    }

    let csv = '';
    const rows = table.querySelectorAll('tr');
    
    rows.forEach(row => {
        const cells = row.querySelectorAll('td, th');
        const rowData = [];
        cells.forEach(cell => {
            rowData.push('"' + cell.textContent.trim().replace(/"/g, '""') + '"');
        });
        csv += rowData.join(',') + '\n';
    });

    const blob = new Blob([csv], { type: 'text/csv' });
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename + '.csv';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    window.URL.revokeObjectURL(url);
}


// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    // Add any global initialization here
    console.log('SRMS initialized');
});
