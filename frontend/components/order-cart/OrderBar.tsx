import { Controller, useFormContext, useWatch } from "react-hook-form"
import { CANAL_MARKETING_OPTIONS, type CanalMarketing } from "@/lib/pedidos"
import { OrderFormValues, getInitials } from "./Types"
import { PriorityField } from "./PriorityField"

export const OrderBar = ({ onChangeClient }: { onChangeClient: () => void }) => {

    const { register, control, setValue } = useFormContext<OrderFormValues>()
    const client = useWatch({ control, name: 'client' })
    const canalMarketing = useWatch({ control, name: 'canalMarketing' })
    const isMercadoLibre = canalMarketing === 'mercadolibre'

    return (
        <section className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-5">
            {/* cliente asignado */}
            <div className="flex min-w-0 items-center justify-center gap-[12px] pr-[10px] pl-[14px] py-1 bg-[#0f192b] border border-[#1b263d] rounded-[12px]">
                <div className="h-10 w-10 shrink-0 place-items-center rounded-full bg-[#193a81]  font-bold text-white grid text-[14px]">{getInitials(client?.nombre_cliente)}</div>
                <div className="flex flex-col min-w-0 flex-1">
                    <label className="text-[10px] font-bold tracking-[.1em] uppercase text-[#8390ab]">Cliente asignado</label>
                    <p className='font-bold whitespace-nowrap overflow-hidden text-ellipsis text-[14px]' >{client?.nombre_cliente}</p>
                    <p className='text-[#a8b3c8] text-[12px] truncate'>{client?.nombre_empresa}</p>
                </div>
                <button type="button" onClick={onChangeClient} className="shrink-0 border-0 bg-transparent px-[6px] py-2 rounded-lg text-[13px] font-semibold text-[#9db9f6] cursor-pointer">Cambiar</button>
            </div>
            {/*selector fechas de entrega */}
            <div className="flex flex-col items-start justify-center gap-[10px]">
                <label className="text-[11px] font-bold tracking-[.1em] uppercase text-[#a8b3c8]">Entrega estimada</label>
                <input type="date" className='w-full h-[44px] px-[14px] rounded-[10px] border border-[#2a3a59] bg-[#08101d] text-[#e7ecf5] font-[inherit] text-[14px] outline-none transition-[border-color,box-shadow] duration-150 [color-scheme:dark]' {...register('deliveryDate', { required: "Elegí una fecha de entrega" })} />
            </div>
            {/* Canal de origen */}
            <div className="flex flex-col gap-2">
                <div className="flex items-baseline justify-between gap-2">
                    <label htmlFor="f-canal-origen" className="text-[#a8b3c8] text-[11px] font-bold tracking-[.08em] uppercase">Origen</label>
                    {isMercadoLibre && (
                        <span className="text-[10px] font-bold text-yellow-300">Prioridad Alta</span>
                    )}
                </div>
                <Controller
                    control={control}
                    name="canalMarketing"
                    render={({ field }) => (
                        <select
                            id="f-canal-origen"
                            value={field.value}
                            onChange={(e) => {
                                const next = e.target.value as CanalMarketing | ''
                                field.onChange(next)
                                if (next === 'mercadolibre') {
                                    setValue('priority', 'alta', { shouldDirty: true })
                                }
                            }}
                            onBlur={field.onBlur}
                            className={`w-full h-[44px] px-[12px] rounded-[10px] border font-[inherit] text-[14px] outline-none transition-[border-color,box-shadow] duration-150 [color-scheme:dark] cursor-pointer ${
                                isMercadoLibre
                                    ? 'border-yellow-400/60 bg-yellow-950/30 text-yellow-200'
                                    : 'border-[#2a3a59] bg-[#08101d] text-[#e7ecf5]'
                            }`}
                        >
                            <option value="">Sin especificar</option>
                            {CANAL_MARKETING_OPTIONS.map((opt) => (
                                <option key={opt.value} value={opt.value}>
                                    {opt.label}
                                </option>
                            ))}
                        </select>
                    )}
                />
            </div>
            <PriorityField />
            <div className="flex flex-col gap-2">
                <div className="flex items-baseline justify-between">
                    <label className="text-[#a8b3c8] text-[11px] font-bold tracking-[.08em] uppercase">Descripción / Observaciones</label>
                    <span className="text-xs text-[#8390ab]">Opcional</span>
                </div>
                <textarea
                    id="f-com"
                    rows={1}
                    placeholder="Notas generales del pedido…"
                    className='w-full h-[44px] rounded-[10px] border border-[#2a3a59] bg-[#08101d] text-[#e7ecf5] font-[inherit] text-[14px] outline-none transition-[border-color,box-shadow] duration-150 [color-scheme:dark] min-h-11 resize-y py-[11px] px-[14px] leading-[1.45]'
                    {...register('comment')}
                />
            </div>
        </section>
    )
}