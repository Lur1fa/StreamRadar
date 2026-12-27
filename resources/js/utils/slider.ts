/** Tells the `slider` class in material.css how much of the track is filled. */
export const filled = (value: number, min: number, max: number) => ({ '--p': `${((value - min) / (max - min)) * 100}%` });
