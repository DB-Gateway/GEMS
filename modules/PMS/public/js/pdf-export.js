/**
 * PDF Export Utility for Gateway PMS
 * Uses html2pdf.js to render and download documents as PDF while previewing in browser.
 */
(function(window) {
    'use strict';

    /**
     * Wait for all images inside an element to be completely loaded.
     */
    async function waitForImages(element) {
        if (!element) return;
        const images = Array.from(element.querySelectorAll('img'));
        await Promise.all(images.map(img => {
            if (img.complete && img.naturalHeight !== 0) {
                return Promise.resolve();
            }
            return new Promise(resolve => {
                img.addEventListener('load', resolve, { once: true });
                img.addEventListener('error', resolve, { once: true });
            });
        }));
    }

    /**
     * Download the specified element as a PDF.
     */
    async function downloadElementAsPdf(options) {
        const {
            element,
            filename = 'document.pdf',
            orientation = 'landscape',
            margin = [8, 8, 8, 8],
            buttonId = 'download-pdf-btn',
            statusId = 'pdf-status',
            beforeGenerate = null,
            afterGenerate = null
        } = options;

        if (!element) {
            console.error('downloadElementAsPdf: element not found');
            return;
        }

        const btn = buttonId ? document.getElementById(buttonId) : null;
        const status = statusId ? document.getElementById(statusId) : null;

        // If already generating, avoid concurrent duplicate runs
        if (btn && btn.disabled) {
            return;
        }

        // Capture or reuse original default button text
        let defaultText = 'Download PDF';
        if (btn) {
            if (!btn.getAttribute('data-default-text')) {
                const currentText = (btn.innerText || btn.textContent || '').trim();
                btn.setAttribute('data-default-text', currentText || defaultText);
            }
            defaultText = btn.getAttribute('data-default-text');
            btn.disabled = true;
            btn.classList.add('is-submitting');
            btn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span><span>Generating PDF…</span>';
        }

        if (status) {
            status.textContent = 'Preparing PDF download...';
            status.style.display = 'inline-block';
        }

        if (typeof window.html2pdf === 'undefined') {
            console.error('downloadElementAsPdf: html2pdf.js library not loaded');
            if (btn) {
                btn.disabled = false;
                btn.classList.remove('is-submitting');
                btn.innerHTML = defaultText;
            }
            if (status) {
                status.textContent = '';
            }
            alert('PDF library not ready. Please refresh the page and try again.');
            return;
        }

        try {
            await waitForImages(element);

            document.body.classList.add('is-generating-pdf');
            if (typeof beforeGenerate === 'function') {
                beforeGenerate();
            }

            if (status) {
                status.textContent = 'Rendering PDF document...';
            }

            const opt = {
                margin: margin,
                filename: filename,
                image: { type: 'jpeg', quality: 0.98 },
                html2canvas: {
                    scale: 2,
                    useCORS: true,
                    logging: false,
                    scrollY: 0,
                    scrollX: 0
                },
                jsPDF: {
                    unit: 'mm',
                    format: 'a4',
                    orientation: orientation
                },
                pagebreak: {
                    mode: ['avoid-all', 'css', 'legacy']
                }
            };

            await window.html2pdf().set(opt).from(element).save();

            if (status) {
                status.textContent = 'PDF downloaded successfully!';
                setTimeout(() => {
                    if (status) status.textContent = '';
                }, 4000);
            }
        } catch (error) {
            console.error('PDF generation error:', error);
            if (status) {
                status.textContent = 'Failed to generate PDF.';
            }
            alert('Failed to generate PDF. Please try again or check your browser settings.');
        } finally {
            document.body.classList.remove('is-generating-pdf');
            if (typeof afterGenerate === 'function') {
                afterGenerate();
            }
            if (btn) {
                btn.disabled = false;
                btn.classList.remove('is-submitting');
                btn.innerHTML = defaultText;
            }
        }
    }

    window.PMS_PDF = {
        download: downloadElementAsPdf,
        waitForImages: waitForImages
    };
})(window);
