{{-- Prints the pages of a print-tickets event on this computer, one document after the other. --}}
@script
<script>
    // Chrome started with --kiosk-printing prints these without a dialog.
    $wire.on('print-tickets', ({ documents }) => {
        const printNext = () => {
            const html = documents.shift();
            if (! html) return;
            const frame = document.createElement('iframe');
            frame.style.cssText = 'position: fixed; width: 0; height: 0; border: 0';
            frame.setAttribute('aria-hidden', 'true');
            frame.tabIndex = -1;
            frame.srcdoc = html;
            frame.onload = () => {
                frame.contentWindow.onafterprint = () => setTimeout(() => {
                    frame.remove();
                    printNext();
                });
                frame.contentWindow.print();
            };
            document.body.append(frame);
        };
        printNext();
    });
</script>
@endscript
