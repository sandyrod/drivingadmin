        // ---------- Ledger "+" → bill one or more packages/services in one invoice ----------
        // With no enrollment package yet, the first unit of the first line becomes it and the rest goes to an additional invoice.
        let pkmStudentId = null;

        function pkmStudent() {
            return pkmStudentId ? students.find(s => s.db_id === pkmStudentId) : null;
        }

        function openAdditionalInvoice(invoiceDbId) {
            window.open(`{{ url('invoices') }}/${invoiceDbId}`, '_blank');
        }

        function pkmPackageOptions() {
            const label = p => `${esc(p.name)} — ${p.lessons ? lessonsText(p.lessons * LESSON_MINUTES) : __('sin clases de manejo')} - ${money(p.current_price)}`;
            const active = packages.filter(p => p.is_active);
            const group = (items, title) => items.length
                ? `<optgroup label="${escapeAttr(title)}">${items.map(p => `<option value="${p.id}">${label(p)}</option>`).join('')}</optgroup>`
                : '';
            return group(active.filter(p => !p.is_individual_service), __('Paquetes'))
                + group(active.filter(p => p.is_individual_service), __('Servicios Individuales'));
        }

        function addPackageLine() {
            const row = document.createElement('div');
            row.className = 'pkm-line flex items-center gap-2';
            row.innerHTML = `
                <select required onchange="renderPackageSummary()" class="pkm-line-package flex-1 min-w-0 bg-slate-950 border border-slate-800 rounded-lg px-3 py-2 text-sm text-slate-100 focus:outline-none focus:border-amber-500">${pkmPackageOptions()}</select>
                <input type="number" min="1" max="99" value="1" required oninput="renderPackageSummary()" aria-label="${escapeAttr(__('Cantidad'))}"
                    class="pkm-line-qty w-16 bg-slate-950 border border-slate-800 rounded-lg px-2 py-2 text-sm text-center text-slate-100 focus:outline-none focus:border-amber-500">
                <select onchange="renderPackageSummary()" aria-label="${escapeAttr(__('Tipo de descuento'))}"
                    class="pkm-line-disc-type w-14 bg-slate-950 border border-slate-800 rounded-lg px-1 py-2 text-sm text-slate-100 focus:outline-none focus:border-amber-500"><option value="percent">%</option><option value="amount">$</option></select>
                <input type="number" min="0" step="0.01" placeholder="0" oninput="renderPackageSummary()" aria-label="${escapeAttr(__('Descuento'))}"
                    class="pkm-line-disc-value w-20 bg-slate-950 border border-slate-800 rounded-lg px-2 py-2 text-sm text-right text-slate-100 focus:outline-none focus:border-amber-500">
                <button type="button" onclick="removePackageLine(this)" title="${escapeAttr(__('Quitar'))}"
                    class="w-7 h-7 shrink-0 rounded-lg text-slate-500 hover:bg-slate-800 hover:text-red-400"><i class="fa-solid fa-trash-can text-xs"></i></button>`;
            document.getElementById('pkm-lines').appendChild(row);
            pkmRefreshLines();
        }

        function removePackageLine(btn) {
            btn.closest('.pkm-line').remove();
            pkmRefreshLines();
        }

        // The only line can't be removed
        function pkmRefreshLines() {
            const rows = document.querySelectorAll('#pkm-lines .pkm-line');
            rows.forEach(r => r.querySelector('button').classList.toggle('invisible', rows.length === 1));
            renderPackageSummary();
        }

        // Lines chosen in the modal: [{ pkg, quantity, discount_type, discount_value }]
        function pkmLines() {
            return [...document.querySelectorAll('#pkm-lines .pkm-line')].map(r => ({
                pkg: packages.find(p => p.id == r.querySelector('.pkm-line-package').value),
                quantity: Math.min(99, Math.max(1, parseInt(r.querySelector('.pkm-line-qty').value, 10) || 1)),
                discount_type: r.querySelector('.pkm-line-disc-type').value,
                discount_value: Math.max(0, parseFloat(r.querySelector('.pkm-line-disc-value').value) || 0),
            })).filter(l => l.pkg);
        }

        function pkmInvoiceDiscount() {
            return {
                type: document.getElementById('pkm-disc-type').value,
                value: Math.max(0, parseFloat(document.getElementById('pkm-disc-value').value) || 0),
            };
        }

        // Same math as App\Support\InvoicePricing: line discounts, then the discount on the total
        const r2 = n => Math.round(n * 100) / 100;
        function pkmDiscount(base, type, value) {
            if (base <= 0 || value <= 0) return 0;
            return r2(Math.min(base, type === 'percent' ? base * Math.min(100, value) / 100 : value));
        }
        function pkmPrice(lines, disc) {
            const priced = lines.map(l => {
                const gross = r2(l.pkg.current_price * l.quantity);
                const discount = pkmDiscount(gross, l.discount_type, l.discount_value);
                return { ...l, gross, discount, subtotal: r2(gross - discount) };
            });
            const subtotal = r2(priced.reduce((sum, l) => sum + l.subtotal, 0));
            const discount = pkmDiscount(subtotal, disc.type, disc.value);
            return { lines: priced, subtotal, discount, total: r2(subtotal - discount) };
        }
        function pkmDiscountText(type, value) {
            return type === 'percent' ? `${value}%` : money(value);
        }

        function openPackageModal(studentDbId) {
            const student = students.find(s => s.db_id === Number(studentDbId));
            if (!student) return;

            if (!packages.some(p => p.is_active)) return showToast(__('No hay paquetes activos (configúralos en "Paquetes")'), 'warning');

            pkmStudentId = student.db_id;
            document.getElementById('pkm-form').reset();
            document.getElementById('pkm-print').checked = true;
            document.getElementById('pkm-student').textContent = `${student.id} · ${student.name}`;
            document.getElementById('pkm-lines').innerHTML = '';
            const date = document.getElementById('pkm-date');
            date.value = todayLocal();
            date.max = todayLocal();
            addPackageLine();

            document.getElementById('package-modal').classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
        }

        function closePackageModal() {
            pkmStudentId = null;
            document.getElementById('package-modal').classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
        }

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && pkmStudentId) closePackageModal();
        });

        // What the lines do to the student's account
        function renderPackageSummary() {
            const student = pkmStudent();
            const lines = pkmLines();
            const box = document.getElementById('pkm-summary');
            if (!student || !lines.length) {
                box.innerHTML = '';
                return;
            }
            const enrolls = !student.package_id;
            const units = lines.reduce((sum, l) => sum + l.quantity, 0);
            // Without an enrollment package and a single unit, nothing goes to an additional invoice (no date or notes)
            document.getElementById('pkm-extra-fields').classList.toggle('hidden', enrolls && units === 1);

            const disc = pkmInvoiceDiscount();
            const priced = pkmPrice(lines, disc);
            const total = priced.total;
            const percentOver = (disc.type === 'percent' && disc.value > 100) || lines.some(l => l.discount_type === 'percent' && l.discount_value > 100);
            const lessons = lines.reduce((sum, l) => sum + l.pkg.lessons * l.quantity, 0);
            const cost = (enrolls ? 0 : student.cost) + total;
            const debt = Math.max(0, Math.round((cost - student.paid) * 100) / 100);
            const row = (label, value, cls = 'text-slate-200') =>
                `<div class="flex justify-between gap-3"><span class="text-slate-500">${label}</span><span class="font-bold ${cls}">${value}</span></div>`;

            const intro = !enrolls
                ? __('Se facturan juntos en una nueva factura.')
                : units === 1
                    ? __('El estudiante no tiene paquete: este será su paquete de inscripción.')
                    : __('El estudiante no tiene paquete: el primero será su paquete de inscripción y el resto va en una factura adicional.');

            box.innerHTML = `
                <p class="text-slate-300 mb-1.5">${intro}</p>
                ${priced.lines.map(l => row(
                    `${esc(l.pkg.name)}${l.quantity > 1 ? ` × ${l.quantity}` : ''}${l.pkg.sale_active ? ' ' + __('(oferta)') : ''}`,
                    l.discount ? `<span class="line-through text-slate-500 font-normal mr-1">${money(l.gross)}</span>${money(l.subtotal)}` : money(l.gross)
                )).join('')}
                <div class="border-t border-slate-800 my-1.5"></div>
                ${priced.discount ? row(__('Subtotal'), money(priced.subtotal)) + row(__('Descuento :d', { d: pkmDiscountText(disc.type, disc.value) }), '-' + money(priced.discount), 'text-emerald-400') : ''}
                ${row(__('Total'), money(total))}
                ${percentOver ? `<p class="text-red-400 font-semibold">${__('El descuento no puede ser mayor a 100%.')}</p>` : ''}
                ${lessons ? row(__('Clases'), '+' + lessonsText(lessons * LESSON_MINUTES), 'text-amber-500') : ''}
                ${row(__('Saldo actual'), money(student.debt), student.debt > 0 ? 'text-red-500' : 'text-green-500')}
                ${row(__('Saldo después'), money(debt), debt > 0 ? 'text-red-500' : 'text-green-500')}`;
        }

        function savePackageModal(e) {
            e.preventDefault();
            const student = pkmStudent();
            const lines = pkmLines();
            if (!student || !lines.length) return;

            const wasEnrolling = !student.package_id;
            const print = document.getElementById('pkm-print').checked;
            const pay = document.getElementById('pkm-pay').checked;
            const saveBtn = document.getElementById('pkm-save');
            saveBtn.disabled = true;

            apiRequest(`{{ url('students') }}/${student.db_id}/charges`, 'POST', {
                items: lines.map(l => ({
                    package_id: l.pkg.id, quantity: l.quantity,
                    discount_type: l.discount_value > 0 ? l.discount_type : null,
                    discount_value: l.discount_value > 0 ? l.discount_value : null,
                })),
                discount_type: pkmInvoiceDiscount().value > 0 ? pkmInvoiceDiscount().type : null,
                discount_value: pkmInvoiceDiscount().value > 0 ? pkmInvoiceDiscount().value : null,
                charge_date: document.getElementById('pkm-date').value || todayLocal(),
                notes: document.getElementById('pkm-notes').value.trim() || null,
            }).then(res => {
                const updated = res.student;
                const idx = students.findIndex(s => s.db_id === updated.db_id);
                if (idx !== -1) students[idx] = updated;

                showToast(res.invoice
                    ? __('Factura :number creada.', { number: res.invoice.number })
                    : __('Paquete asignado a :name.', { name: updated.name }), 'success');
                closePackageModal();

                // Student page: keep the profile's package fields in sync so saving the profile doesn't undo it
                const editing = getEditingStudent();
                if (editing) {
                    if (editing.db_id === updated.db_id) {
                        renderPlanOptions(updated.plan, updated.cost || 0);
                        document.getElementById('stu-plan').value = updated.plan || '';
                        document.getElementById('stu-cost').value = updated.cost || 0;
                        document.getElementById('stu-paid').value = updated.paid || 0;
                        document.getElementById('stu-debt').value = updated.debt || 0;
                    }
                    renderStudentFormExtras(editing);
                }
                initAgenda();
                populatePaymentStudentsDropdown();
                updateDashboardMetrics();
                renderSheetTable();

                // Enrolling: the student's invoice already lists every line
                if (print) (res.invoice && !wasEnrolling) ? openAdditionalInvoice(res.invoice.db_id) : openInvoice(updated.db_id);
                if (pay && updated.debt > 0) openPaymentModal(updated.db_id, res.invoice?.db_id || null);
            }).catch(err => showToast(err.message, 'warning'))
              .finally(() => { saveBtn.disabled = false; });
        }
