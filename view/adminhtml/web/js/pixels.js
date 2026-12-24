define(["./tools","mage/translate"],function(ui,$t) {
    'use strict';
    const {t,button:btn}=ui;
    function difference(a,b,output,tolerance) {
        let changed=0;
        for (let i=0;i<output.length;i+=4) {
            let mismatch=false;
            for (let k=0;k<4;k++) if (Math.abs(a[i+k]-b[i+k])>tolerance) mismatch=true;
            if (mismatch) {
                changed++; output[i]=221;output[i+1]=39;output[i+2]=73;
            } else {
                const gray=Math.round(150+(a[i]+a[i+1]+a[i+2])/8);
                output[i]=output[i+1]=output[i+2]=gray;
            }
            output[i+3]=255;
        }
        return changed;
    }
    function open({dialog,modal,run}) {
        const get=s=>dialog.querySelector(s);
        const picker=(label,key)=>`<label class="ke-field">${t(label)}<input type="file" accept="image/png" data-capture="${key}"></label>`;
        modal('Pixel comparison',`<p>${t('Use two PNG captures of the same view. Images stay in this browser. Red marks changed pixels. Compare captures at the same zoom and viewport.')}</p>
            <div class="ke-pair">${picker('Reference screenshot','old')}${picker('Current screenshot','new')}</div>
            <label class="ke-field">${t('Channel tolerance')} <input type="number" min="0" max="255" value="8" data-tolerance></label>
            <p data-measure aria-live="polite"></p><canvas hidden class="ke-difference"></canvas>
            <div>${btn('save-image','Download difference','ke-quiet','','hidden')}</div>`,'Compare pixels',compare);
        dialog.classList.add('ke-wide');
        const canvas=get('canvas'), save=get('[data-act=save-image]');
        save.onclick=event=>{
            event.stopPropagation();
            canvas.toBlob(blob=>{
                if (!blob) return;
                const link=document.createElement('a');
                link.href=URL.createObjectURL(blob);link.download='email-difference.png';
                link.click();setTimeout(()=>URL.revokeObjectURL(link.href),3000);
            });
        };
        dialog.querySelectorAll('input').forEach(input=>input.oninput=()=>{
            canvas.hidden=save.hidden=true;get('[data-measure]').textContent='';
        });
        async function read(key) {
            const file=get(`[data-capture="${key}"]`).files[0];
            if (!file || file.size>12000000) throw new Error($t('Choose two PNG screenshots up to 12 MB each.'));
            const bytes=new DataView(await file.slice(0,24).arrayBuffer());
            if (bytes.byteLength<24 || bytes.getUint32(0)!==0x89504e47 || bytes.getUint32(4)!==0x0d0a1a0a
                || bytes.getUint32(16)*bytes.getUint32(20)>8000000 || Math.max(bytes.getUint32(16),bytes.getUint32(20))>15000) {
                throw new Error($t('Use a valid PNG up to eight megapixels.'));
            }
            return createImageBitmap(file);
        }
        async function compare() {
            const tolerance=get('[data-tolerance]').valueAsNumber;
            if (!(tolerance>=0 && tolerance<=255)) throw new Error($t('Choose a tolerance between 0 and 255.'));
            const a=await read('old');
            let b;
            try {
                b=await read('new');
                if (a.width!==b.width || a.height!==b.height) throw new Error($t('Match the image dimensions before comparing.'));
                canvas.width=a.width;canvas.height=a.height;
                const ctx=canvas.getContext('2d',{willReadFrequently:true});
                const image=img=>{
                    ctx.clearRect(0,0,a.width,a.height);
                    ctx.drawImage(img,0,0);return ctx.getImageData(0,0,a.width,a.height);
                };
                const original=image(a),current=image(b),output=ctx.createImageData(a.width,a.height);
                const count=difference(original.data,current.data,output.data,tolerance);
                ctx.putImageData(output,0,0);
                get('[data-measure]').textContent=`${count.toLocaleString()} ${$t('changed pixels')} · ${(count*100/(a.width*a.height)).toFixed(3)}% · ${a.width} × ${a.height}`;
                canvas.hidden=save.hidden=false;
            } finally {a.close();b?.close();}
        }
    }
    open.difference=difference;
    return open;
});
